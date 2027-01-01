<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PhoneVerifyTest extends TestCase
{
    use RefreshDatabase;

    private function newMember(): User
    {
        $u = User::factory()->phoneUnverified()->create(['name' => '新會員']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    // 從 log 抓出這次寄的認證碼（SMS_DRIVER=log）
    private function sendAndCatchCode(User $u, string $phone = '0912345678'): string
    {
        $code = null;
        Log::listen(function ($e) use (&$code) {
            if (preg_match('/認證碼 (\d{6})/u', (string) ($e->context['text'] ?? ''), $m)) {
                $code = $m[1];
            }
        });
        $this->actingAs($u)->post('/phone/send', ['phone' => $phone])->assertRedirect('/phone/verify');
        $this->assertNotNull($code);

        return $code;
    }

    public function test_member_pages_need_phone_verified(): void
    {
        $u = $this->newMember();
        $this->actingAs($u)->get('/diaries')->assertRedirect('/phone/verify');
        $this->actingAs($u)->get('/')->assertRedirect('/phone/verify');
        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('手機認證')->assertSee('support@loveuno.com');
    }

    public function test_send_code_then_verify(): void
    {
        $u = $this->newMember();
        $code = $this->sendAndCatchCode($u, '0912-345-678');
        $u->refresh();
        $this->assertSame('0912345678', $u->phone_pending);
        $this->assertNotSame($code, $u->phone_code_hash); // 只存雜湊
        $this->actingAs($u)->get('/phone/verify')->assertSee('輸入認證碼')->assertSee('0912345678');

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->actingAs($u)->post('/phone/verify', ['code' => $wrong])->assertSessionHasErrors(['code' => '認證碼不對，還可以再試 4 次。']);
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertRedirect('/');
        $u->refresh();
        $this->assertSame('0912345678', $u->phone);
        $this->assertNotNull($u->phone_verified_at);
        $this->assertNull($u->phone_code_hash);
        $this->actingAs($u)->get('/')->assertOk();
        $this->assertArrayNotHasKey('phone', $u->toArray());
    }

    // 「完成手機認證 +10」在認證當下就入帳，不必等打開愛積點頁（小霏 11/4 帳本：手機 11/2 認證、點數 11/4 才進來）
    public function test_phone_points_given_at_verification(): void
    {
        $u = $this->newMember();
        $code = $this->sendAndCatchCode($u);
        $this->assertSame(0, \DB::table('point_transactions')->where('user_id', $u->id)->where('ref', 'once')->where('type', 'phone')->count());
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertRedirect('/');
        $this->assertSame(1, \DB::table('point_transactions')->where('user_id', $u->id)->where('ref', 'once')->where('type', 'phone')->count());
    }

    public function test_validation_expiry_attempts_and_rate_limit(): void
    {
        $u = $this->newMember();
        $this->actingAs($u)->post('/phone/send', ['phone' => '02-12345678'])->assertSessionHasErrors('phone');
        $code = $this->sendAndCatchCode($u);
        // 60 秒內不能再寄
        $this->actingAs($u)->post('/phone/send', ['phone' => '0912345678'])->assertSessionHasErrors('phone');

        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($u)->post('/phone/verify', ['code' => $wrong]);
        }
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertSessionHasErrors(['code' => '輸入錯太多次了，請重新寄一次認證碼。']);

        // 過期
        $u->forceFill(['phone_code_attempts' => 0, 'phone_code_hash' => Hash::make('123456'), 'phone_code_expires_at' => now()->subMinute()])->save();
        $this->actingAs($u)->post('/phone/verify', ['code' => '123456'])->assertSessionHasErrors(['code' => '認證碼已經過期了，請重新寄一次。']);
        $this->assertNull($u->fresh()->phone_verified_at);
    }

    public function test_one_phone_one_account(): void
    {
        User::factory()->create(['phone' => '0912345678']);
        $u = $this->newMember();
        $this->actingAs($u)->post('/phone/send', ['phone' => '0912345678'])
            ->assertSessionHasErrors(['phone' => '這支手機已經用在別的帳號了。如果是您本人的，請寫信跟我們聯繫。']);
    }

    public function test_twsms_driver_posts_and_handles_errors(): void
    {
        config(['loveuno.sms.driver' => 'twsms', 'loveuno.sms.twsms_username' => 'u', 'loveuno.sms.twsms_password' => 'p']);
        Http::fake(['api.twsms.com/*' => Http::sequence()->push(['code' => '00020', 'text' => 'no credit'])->push(['code' => '00000', 'msgid' => '1'])]);
        $u = $this->newMember();

        $this->actingAs($u)->post('/phone/send', ['phone' => '0912345678'])->assertSessionHasErrors(['phone' => '簡訊發送額度不足，請寫信跟我們聯繫。']);
        $this->assertNull($u->fresh()->phone_pending); // 寄不出去就不動狀態

        $this->travel(2)->minutes();
        $this->actingAs($u)->post('/phone/send', ['phone' => '0912345678'])->assertRedirect('/phone/verify');
        Http::assertSent(fn ($req) => $req->url() === 'https://api.twsms.com/json/sms_send.php'
            && $req['mobile'] === '0912345678' && str_contains($req['message'], 'CCNDA簡訊：愛諾園手機認證碼') && (int) $req['expirytime'] === 600);
    }

    public function test_verified_member_changes_number_with_password(): void
    {
        $u = User::factory()->create(['phone' => '0911111111']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $this->actingAs($u)->get('/phone/verify')->assertRedirect('/me/verify');
        $this->actingAs($u)->get('/center/account')->assertSee('0911***111');
        $this->actingAs($u)->post('/phone/send', ['phone' => '0922222222'])->assertSessionHasErrors('current_password');
        $this->actingAs($u)->post('/phone/send', ['phone' => '0922222222', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');

        $code = null;
        Log::listen(function ($e) use (&$code) {
            if (preg_match('/認證碼 (\d{6})/u', (string) ($e->context['text'] ?? ''), $m)) {
                $code = $m[1];
            }
        });
        $this->actingAs($u)->post('/phone/send', ['phone' => '0922222222', 'current_password' => 'password'])->assertRedirect('/phone/verify');
        $this->actingAs($u)->get('/phone/verify')->assertSee('更換手機號碼');
        $this->actingAs($u)->get('/')->assertOk(); // 換號碼中，原本的認證還在
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertRedirect('/me/verify');
        $this->assertSame('0922222222', $u->fresh()->phone);
    }

    public function test_unverified_phone_members_are_hidden_from_others(): void
    {
        $hidden = $this->newMember();
        $me = User::factory()->create();
        Profile::create(['user_id' => $me->id, 'gender' => '男', 'birth_year' => 1990]);
        $this->actingAs($me)->get('/members')->assertDontSee(route('members.show', $hidden), false);
        $this->actingAs($me)->get("/notes/{$hidden->id}")->assertNotFound();
    }

    public function test_per_number_limit_and_masked_log(): void
    {
        config(['loveuno.sms.driver' => 'twsms', 'loveuno.sms.twsms_username' => 'u', 'loveuno.sms.twsms_password' => 'p']);
        Http::fake(['api.twsms.com/*' => Http::response(['code' => '00031'])]);
        $logged = [];
        Log::listen(function ($e) use (&$logged) {
            $logged[] = json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
        foreach (range(1, 3) as $i) {
            $u = $this->newMember();
            $this->actingAs($u)->post('/phone/send', ['phone' => '0933333333']);
        }
        $u = $this->newMember();
        $this->actingAs($u)->post('/phone/send', ['phone' => '0933333333'])->assertSessionHasErrors('phone');
        $this->assertStringContainsString('寄太多次', session('errors')->first('phone'));
        Http::assertSentCount(3);
        $this->assertStringNotContainsString('0933333333', implode(' ', $logged));
    }

    public function test_production_refuses_log_driver(): void
    {
        // 直接測 Sms（整個請求切到 production 時，測試的 CSRF 豁免也會失效）
        $this->app['env'] = 'production';
        $r = \App\Support\Sms::send('0912345678', 'x', 600);
        $this->assertFalse($r['ok']);
        $this->assertSame('簡訊服務還沒設定好，請寫信跟我們聯繫。', $r['message']);
    }

    public function test_foreign_numbers_like_old_site(): void
    {
        $this->assertSame(['+852-91234567', null], \App\Support\Phone::normalize('852', '091234567')); // 開頭的 0 拿掉
        $this->assertSame(['0912345678', null], \App\Support\Phone::normalize('886', '0912-345-678'));
        $this->assertNull(\App\Support\Phone::normalize('852', '12345')[0]);   // 太短
        $this->assertNull(\App\Support\Phone::normalize('999', '91234567')[0]); // 沒有這個國碼
        $x = User::factory()->phoneUnverified()->create();
        $this->actingAs($x)->post('/phone/send', ['phone_country' => '999', 'phone' => '91234567'])->assertSessionHasErrors(['phone_country' => '請選擇國碼。']);
        $this->flushSession(); // 上一個請求的 old() 不要帶到下一個
        $this->assertSame('85291234567', \App\Support\Phone::toTwsms('+852-91234567'));
        $this->assertSame('0912345678', \App\Support\Phone::toTwsms('0912345678'));

        $u = User::factory()->phoneUnverified()->create(['name' => '香港會員']);
        \App\Models\Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '香港']);
        $this->actingAs($u)->get('/phone/verify')->assertSee('value="852" selected', false); // 居住地是香港，先選好
        Log::spy();
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '852', 'phone' => '91234567'])->assertRedirect('/phone/verify');
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $ctx = []) => ($ctx['mobile'] ?? null) === '85291234567');
        $this->assertSame('+852-91234567', $u->fresh()->phone_pending);

        // 同一支號碼不同寫法也算同一支
        $other = User::factory()->phoneUnverified()->create();
        User::whereKey($u->id)->update(['phone' => '+852-91234567']);
        $this->actingAs($other)->post('/phone/send', ['phone_country' => '852', 'phone' => '091234567'])
            ->assertSessionHasErrors(['phone' => '這支手機已經用在別的帳號了。如果是您本人的，請寫信跟我們聯繫。']);
    }

    public function test_expires_after_twelve_months(): void
    {
        $u = User::factory()->create(['phone' => '0911111111', 'phone_verified_at' => now()->subMonths(12)->subDay()]);
        $fresh = User::factory()->create(['phone' => '0922222222', 'phone_verified_at' => now()->subMonths(11)]);
        $this->assertFalse($u->hasValidPhone());
        $this->assertTrue($fresh->hasValidPhone());
        $this->assertSame([$fresh->id], User::whereKey([$u->id, $fresh->id])->phoneVerified()->pluck('id')->all());

        // 登入就要重新認證；號碼留著預填、也還擋別人
        $this->actingAs($u)->get('/diaries')->assertRedirect('/phone/verify')->assertSessionHas('status', fn ($s) => str_contains($s, '超過 12 個月'));
        $this->assertNull($u->fresh()->phone_verified_at);
        $this->assertSame('0911111111', $u->fresh()->phone);
        $this->actingAs($u)->get('/phone/verify')->assertSee('請重新認證一次')->assertSee('value="0911111111"', false);
        $u = $u->fresh();
        $code = $this->sendAndCatchCode($u, '0911111111');
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertRedirect('/');
        $this->assertTrue($u->fresh()->hasValidPhone());

        // 每天的排程：很久沒登入的也拿掉
        $old = User::factory()->create(['phone' => '0933333333', 'phone_verified_at' => now()->subMonths(13)]);
        $this->artisan('phone:expire')->assertSuccessful();
        $this->assertNull($old->fresh()->phone_verified_at);
        $this->assertNotNull($fresh->fresh()->phone_verified_at);
        $this->actingAs($fresh)->get('/center/account')->assertSee('認證到 ' . now()->subMonths(11)->addMonthsNoOverflow(12)->format('Y/n/j'));
    }

    public function test_unverified_profile_is_hidden_even_by_url(): void
    {
        $new = User::factory()->phoneUnverified()->create(['name' => '新會員']);
        \App\Models\Profile::create(['user_id' => $new->id, 'gender' => '女', 'birth_year' => 1990]);
        $other = User::factory()->create();
        \App\Models\Profile::create(['user_id' => $other->id, 'gender' => '男', 'birth_year' => 1990]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($other)->get("/members/{$new->id}")->assertNotFound();
        $this->actingAs($admin)->get("/members/{$new->id}")->assertOk();
        $new->forceFill(['phone' => '0955555555', 'phone_verified_at' => now()])->save();
        $this->actingAs($other)->get("/members/{$new->id}")->assertOk();
    }

    // ── 收不到認證碼：傳簡訊到協會手機、人工驗證（熊叔叔 2026-12-01，Asana 1221039510745849）──

    public function test_verify_page_tells_member_to_sms_member_number_to_association_phone(): void
    {
        $u = $this->newMember();

        $html = $this->actingAs($u)->get('/phone/verify')->assertOk()->getContent();

        $this->assertStringContainsString('傳簡訊到協會手機 <strong>0981-454-265</strong>', $html);
        $this->assertStringContainsString("簡訊內容寫您的會員編號（<strong>{$u->id}</strong>）", $html);
        $this->assertStringContainsString('用人工幫您完成認證', $html);
    }

    public function test_verify_page_shows_legacy_number_for_member_imported_from_old_site(): void
    {
        $u = $this->newMember();
        $u->forceFill(['legacy_id' => 1012345])->save();

        $html = $this->actingAs($u)->get('/phone/verify')->assertOk()->getContent();

        $this->assertStringContainsString('會員編號（<strong>1012345</strong>）', $html);
        $this->assertStringNotContainsString("會員編號（<strong>{$u->id}</strong>）", $html);
    }

    public function test_help_sms_number_follows_config_on_verify_page_and_faq(): void
    {
        config(['loveuno.help_sms_number' => '0900-000-111']);
        $u = $this->newMember();

        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('0900-000-111')->assertDontSee('0981-454-265');
        $this->get('/faq')->assertOk()->assertSee('傳簡訊到協會手機 0900-000-111');
    }

    // 中國認證（熊叔叔 2027-01-01）：不寄簡訊、不會自己通過，記下號碼等同工核對
    public function test_wechat_request_stores_number_without_sms_or_verifying(): void
    {
        Http::fake();
        $u = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertDontSee('用微信認證'); // 還沒試過簡訊：看不到、也不收
        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345678'])->assertSessionHasErrors('phone');
        $this->assertNull($u->fresh()->phone_pending);
        $this->triedSms($u, '+86-13812345678');
        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('用微信認證')->assertSee(route('phone.wechat'), false);
        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345670'])->assertSessionHasErrors('phone'); // 沒寄過的另一支

        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '886', 'phone' => '0912345678'])->assertSessionHasErrors('phone_country');
        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '1381234567'])->assertSessionHasErrors('phone');
        $this->assertNull($u->fresh()->phone_pending);

        $this->actingAs($u)->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345678'])->assertRedirect(route('phone.notice'));
        $f = $u->fresh();
        $this->assertSame('+86-13812345678', $f->phone_pending);
        $this->assertNull($f->phone_verified_at, '只是申請，沒有通過');
        $this->assertNull($f->phone);
        $this->assertSame('+86-13812345678', $f->wechatPhone());
        Http::assertNothingSent();
        $this->actingAs($f)->get('/phone/verify')->assertOk()->assertSee(config('loveuno.help_wechat'))->assertSee('+86-13812345678')->assertSee((string) $f->id);
        $this->actingAs($f)->get('/members')->assertRedirect(route('phone.notice'));
        $this->actingAs($f)->from('/phone/verify')->post('/phone/verify', ['code' => '000000'])->assertSessionHasErrors('code');

        $this->actingAs($f)->post('/phone/reset')->assertRedirect(route('phone.notice'));
        $this->assertNull($u->fresh()->wechatPhone());
    }

    public function test_wechat_number_already_used_or_verified_member(): void
    {
        User::factory()->create(['phone' => '+86-13812345678', 'phone_verified_at' => now()]);
        $u = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345678'])->assertSessionHasErrors('phone');
        $ok = User::factory()->create(['phone' => '+886912000111', 'phone_verified_at' => now()]);
        $this->actingAs($ok)->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345679'])->assertRedirect(route('verify.index'));
        $this->assertNull($ok->fresh()->phone_pending);
    }

    // 後台手動通過：換成這次申請的號碼（認證過期、換了號碼的人也是）
    public function test_admin_approves_wechat_request(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        foreach ([null, '+86-13900000001'] as $i => $old) {
            $u = User::factory()->create(['phone' => $old, 'phone_verified_at' => null]);
            $new = '1381234567' . $i;
            $this->triedSms($u, '+86-' . $new);
            $this->actingAs($u)->post('/phone/wechat', ['phone_country' => '86', 'phone' => $new])->assertRedirect(route('phone.notice'));
            $this->actingAs($admin)->get("/admin/members/{$u->id}")->assertOk()->assertSee('微信認證')->assertSee('+86-' . $new);
            $this->actingAs($admin)->post(route('admin.members.phone-verify', $u), ['note' => '微信核對', 'checked_phone' => '+86-' . $new])->assertRedirect();
            $f = $u->fresh();
            $this->assertSame('+86-' . $new, $f->phone);
            $this->assertNotNull($f->phone_verified_at);
            $this->assertNull($f->phone_pending);
        }
    }

    // 剛寄第一次看不到微信；同一支大陸手機寄第二次、或認證碼過期才出現；台灣號碼一直沒有
    public function test_wechat_button_only_after_sms_really_failed(): void
    {
        foreach (['+86-13812345678' => true, '0912345678' => false] as $phone => $mainland) {
            $u = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
            $u->forceFill(['phone_pending' => $phone, 'phone_code_hash' => 'x', 'phone_code_expires_at' => now()->addMinutes(5)])->save();
            $this->triedSms($u, $phone, 1);
            $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('輸入認證碼')->assertDontSee('用微信認證');
            $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345678'])->assertSessionHasErrors('phone');

            $this->triedSms($u, $phone, 1);
            $r = $this->actingAs($u->fresh())->get('/phone/verify')->assertOk()->assertSee('輸入認證碼');
            $mainland ? $r->assertSee('用微信認證')->assertSee('value="13812345678"', false) : $r->assertDontSee('用微信認證');
        }

        // 只寄過一次、等到過期：不算；同一支再寄一次才算
        $u = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
        $u->forceFill(['phone_pending' => '+86-13812345671', 'phone_code_hash' => 'x', 'phone_code_expires_at' => now()->subMinute()])->save();
        $this->triedSms($u, '+86-13812345671', 1);
        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('寄認證碼')->assertSee('value="13812345671"', false)->assertDontSee('用微信認證');
        $this->actingAs($u)->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345671'])->assertSessionHasErrors('phone');
        $this->assertNull($u->fresh()->wechatPhone());
        $this->triedSms($u, '+86-13812345671', 1);
        $this->actingAs($u->fresh())->get('/phone/verify'); // 用掉上一次的錯誤訊息
        $this->get('/phone/verify')->assertOk()->assertSee('用微信認證');
        $this->actingAs($u)->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13812345671'])->assertRedirect(route('phone.notice'))->assertSessionHasNoErrors();
        $this->assertSame('+86-13812345671', $u->fresh()->wechatPhone());
    }

    // 次數照「同一個會員、同一支號碼」算
    public function test_wechat_needs_same_member_and_same_number(): void
    {
        $a = $this->newMember();
        $b = $this->newMember();
        $send = fn (User $u, string $p) => $this->actingAs($u->fresh())->post('/phone/send', ['phone_country' => '86', 'phone' => $p])->assertSessionHasNoErrors();
        $ask = fn (User $u, string $p) => $this->actingAs($u->fresh())->from('/phone/verify')->post('/phone/wechat', ['phone_country' => '86', 'phone' => $p]);
        $send($a, '13800000001');
        $send($b, '13800000002');
        $this->travel(61)->seconds();
        $send($a, '13800000001');
        $send($b, '13800000002');

        $ask($a, '13800000002')->assertSessionHasErrors('phone');
        $ask($b, '13800000001')->assertSessionHasErrors('phone');
        $this->assertNull($a->fresh()->wechatPhone());
        $this->assertNull($b->fresh()->wechatPhone());

        // 同一個會員，兩支號碼各寄一次也不算
        $c = $this->newMember();
        $send($c, '13800000003');
        $this->travel(61)->seconds();
        $send($c, '13800000004');
        $ask($c, '13800000003')->assertSessionHasErrors('phone');
        $ask($c, '13800000004')->assertSessionHasErrors('phone');

        $ask($a, '13800000001')->assertSessionHasNoErrors();
        $this->assertSame('+86-13800000001', $a->fresh()->wechatPhone());
    }

    // 簡訊商退回兩次也算；號碼沒寫進資料庫，回到頁面還是先填好剛才那支、看得到微信認證
    public function test_wechat_after_provider_failures_and_number_is_prefilled(): void
    {
        config(['loveuno.sms.driver' => 'twsms', 'loveuno.sms.twsms_username' => 'u', 'loveuno.sms.twsms_password' => 'p']);
        Http::fake(['api.twsms.com/*' => Http::response(['code' => '00020', 'text' => 'no credit'])]);
        $u = $this->newMember();
        $post = fn () => $this->actingAs($u->fresh())->from('/phone/verify')->post('/phone/send', ['phone_country' => '86', 'phone' => '13800000005'])->assertSessionHasErrors('phone');
        $post();
        $this->get('/phone/verify');
        $this->get('/phone/verify')->assertSee('value="13800000005"', false)->assertDontSee('用微信認證');
        $this->travel(61)->seconds();
        $post();
        $this->get('/phone/verify');
        $this->get('/phone/verify')->assertSee('value="13800000005"', false)->assertSee('用微信認證');
        $this->assertNull($u->fresh()->phone_pending);
        $this->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13800000005'])->assertSessionHasNoErrors();
        $this->assertSame('+86-13800000005', $u->fresh()->wechatPhone());
    }

    // 認證過期的人改填新號碼、認證碼又過期：先填好的是剛才那支，不是舊號碼
    public function test_expired_code_prefills_the_number_just_tried(): void
    {
        $u = $this->newMember();
        $u->forceFill(['phone' => '0911222333', 'phone_pending' => '+86-13800000006', 'phone_code_hash' => 'x', 'phone_code_expires_at' => now()->subMinute()])->save();
        $this->actingAs($u)->get('/phone/verify')->assertOk()->assertSee('value="13800000006"', false)->assertDontSee('0911222333')->assertDontSee('用微信認證');
    }

    // 舊號碼 A 的認證碼過期了，新號碼 B 連兩次被簡訊商退回：畫面帶 B，也看得到 B 的微信認證
    public function test_new_number_rejected_twice_replaces_old_expired_number_on_page(): void
    {
        config(['loveuno.sms.driver' => 'twsms', 'loveuno.sms.twsms_username' => 'u', 'loveuno.sms.twsms_password' => 'p']);
        Http::fake(['api.twsms.com/*' => Http::response(['code' => '00020', 'text' => 'no credit'])]);
        $u = $this->newMember();
        $u->forceFill(['phone_pending' => '+86-13800000007', 'phone_code_hash' => 'x', 'phone_code_expires_at' => now()->subMinute()])->save();
        foreach ([1, 2] as $time) {
            $this->travel(61)->seconds();
            $this->actingAs($u->fresh())->from('/phone/verify')->post('/phone/send', ['phone_country' => '86', 'phone' => '13800000008'])->assertSessionHasErrors('phone');
            $this->get('/phone/verify'); // 用掉錯誤訊息和剛才填的字
            $r = $this->get('/phone/verify')->assertOk()->assertSee('value="13800000008"', false)->assertDontSee('13800000007');
            $time === 2 ? $r->assertSee('用微信認證') : $r->assertDontSee('用微信認證');
        }
        $this->assertSame('+86-13800000007', $u->fresh()->phone_pending, '退回的不動資料庫');
        $this->post('/phone/wechat', ['phone_country' => '86', 'phone' => '13800000008'])->assertSessionHasNoErrors();
        $this->assertSame('+86-13800000008', $u->fresh()->wechatPhone());
    }

    private function triedSms(User $u, string $phone, int $times = 2): void
    {
        for ($i = 0; $i < $times; $i++) {
            \Illuminate\Support\Facades\RateLimiter::hit(\App\Http\Controllers\Auth\PhoneVerifyController::triesKey($u, $phone), 86400);
        }
        \Illuminate\Support\Facades\Cache::put('phone-tried:' . $u->id, $phone, 86400);
    }

    // ── 美國、加拿大簡訊同意（0.51.13）──
    public function test_us_number_needs_consent_before_anything_is_sent(): void
    {
        $u = $this->newMember();
        Log::spy();
        foreach ([[], ['sms_consent' => '0'], ['sms_consent' => '']] as $extra) {
            $this->actingAs($u)->post('/phone/send', ['phone_country' => '1', 'phone' => '2025550123'] + $extra)->assertSessionHasErrors('sms_consent');
        }
        Log::shouldNotHaveReceived('info');
        $this->assertNull($u->fresh()->phone_pending);
        $this->assertDatabaseCount('sms_consents', 0);

        // 忘了勾不算次數：補勾馬上就能寄（不會被 60 秒一次擋住）
        $this->travelTo(now()->startOfSecond());
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '1', 'phone' => '202-555-0123', 'sms_consent' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/phone/verify');
        Log::shouldHaveReceived('info')->once()->withArgs(fn ($m, $ctx = []) => ($ctx['mobile'] ?? null) === '12025550123');
        $this->assertDatabaseHas('sms_consents', ['user_id' => $u->id, 'phone' => '+1-2025550123', 'source' => 'web:/phone/verify',
            'text_version' => \App\Support\SmsConsent::TEXT_VERSION, 'created_at' => now()->toDateTimeString()]);
    }

    public function test_every_send_needs_its_own_consent(): void
    {
        $u = $this->newMember();
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '1', 'phone' => '2025550123', 'sms_consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/phone/reset');
        $this->travel(2)->minutes();
        $this->get('/phone/verify')->assertSee('name="sms_consent"', false)->assertDontSee('value="1" checked', false); // 重寄時又是沒勾
        $this->post('/phone/send', ['phone_country' => '1', 'phone' => '2025550123'])->assertSessionHasErrors('sms_consent');
        $this->post('/phone/send', ['phone_country' => '1', 'phone' => '2025550123', 'sms_consent' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('sms_consents', 2);
    }

    // 勾了同意、但別的欄位填錯退回來：不可以幫他勾回來
    public function test_consent_is_never_rechecked_after_an_error_on_either_form(): void
    {
        $member = User::factory()->create(['phone' => '0911222333', 'phone_verified_at' => now(), 'password' => Hash::make('secret-pass-1')]);
        Profile::create(['user_id' => $member->id, 'gender' => '女', 'birth_year' => 1990]);
        Log::spy();
        foreach ([[$this->newMember(), '/phone/verify', []], [$member, route('center.account', absolute: false), ['current_password' => 'secret-pass-1']]] as [$u, $url, $extra]) {
            $this->flushSession(); // 換人登入
            $html = $this->actingAs($u)->from($url)->followingRedirects()
                ->post('/phone/send', ['phone_country' => '1', 'phone' => '123', 'sms_consent' => '1'] + $extra)->assertOk()->getContent();
            $this->assertStringContainsString('id="phone-error"', $html, $url); // 真的是退回來的那一頁
            $this->assertMatchesRegularExpression('/<option value="1"[^>]*selected/', $html, $url); // 國碼有留著
            $this->assertSame(1, preg_match('/<input id="sms_consent"[^>]*>/', $html, $m), $url);
            $this->assertStringNotContainsString('checked', $m[0], $url);
        }
        Log::shouldNotHaveReceived('info');
        $this->assertDatabaseCount('sms_consents', 0);
    }

    // 同意是一支號碼一次：換另一支 +1 號碼沒有勾，不寄、也不多一筆紀錄
    public function test_consent_for_one_number_does_not_cover_another_on_either_form(): void
    {
        $member = User::factory()->create(['phone' => '0911222333', 'phone_verified_at' => now(), 'password' => Hash::make('secret-pass-1')]);
        Profile::create(['user_id' => $member->id, 'gender' => '女', 'birth_year' => 1990]);
        Log::spy();
        foreach ([[$this->newMember(), '/phone/verify', [], '202555013'], [$member, route('center.account', absolute: false), ['current_password' => 'secret-pass-1'], '202555014']] as $i => [$u, $url, $extra, $prefix]) {
            $this->flushSession(); // 換人登入
            $this->actingAs($u)->from($url)->post('/phone/send', ['phone_country' => '1', 'phone' => $prefix . '1', 'sms_consent' => '1'] + $extra)->assertSessionHasNoErrors();
            $this->assertDatabaseCount('sms_consents', $i + 1);
            $this->travel(2)->minutes();
            $this->from($url)->post('/phone/send', ['phone_country' => '1', 'phone' => $prefix . '2'] + $extra)->assertSessionHasErrors('sms_consent');
            Log::shouldHaveReceived('info')->times($i + 1); // 只有勾了的那次有寄
            $this->assertDatabaseCount('sms_consents', $i + 1);
            $this->assertSame('+1-' . $prefix . '1', $u->fresh()->phone_pending, $url); // 還是原來那支在等認證
        }
    }

    public function test_other_countries_send_without_consent_and_leave_no_record(): void
    {
        foreach ([['886', '0912345678'], ['852', '91234567'], ['61', '412345678']] as [$country, $phone]) {
            $this->actingAs($this->newMember())->post('/phone/send', ['phone_country' => $country, 'phone' => $phone])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->newMember())->post('/phone/send', ['phone' => '0987654321'])->assertSessionHasNoErrors(); // 沒送國碼＝台灣
        $this->assertDatabaseCount('sms_consents', 0);
    }

    public function test_consent_box_is_unchecked_with_required_disclosures_on_both_forms(): void
    {
        $member = User::factory()->create(['phone' => '0911222333', 'phone_verified_at' => now()]);
        Profile::create(['user_id' => $member->id, 'gender' => '女', 'birth_year' => 1990]);
        foreach ([[$this->newMember(), '/phone/verify'], [$member, route('center.account', absolute: false)]] as [$u, $url]) {
            $html = $this->actingAs($u)->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<input id="sms_consent"[^>]*>/', $html, $m), $url);
            $this->assertStringNotContainsString('checked', $m[0]);
            foreach (['Message and data rates may apply.', 'One message per verification request.', 'To stop receiving messages or to get help, email support@loveuno.com.', 'Members who cannot receive SMS can email support@loveuno.com, and our staff will verify the number manually.', '收不到簡訊，可以寫信到 support@loveuno.com，我們會用人工幫您認證。', '要停止收簡訊，或需要幫忙，也請寫信到這個信箱。', '/terms#sms', '/privacy#sms', '中華基督教網路發展協會'] as $need) {
                $this->assertStringContainsString($need, $html, $url);
            }
        }
        foreach (['/terms', '/privacy', '/phone/verify'] as $url) { // 現在的簡訊商不會處理回覆，不能叫會員回 STOP／HELP
            $this->actingAs($this->newMember())->get($url)->assertOk()->assertDontSee('STOP')->assertDontSee('HELP');
        }
        $this->get('/terms')->assertSee('Members who cannot receive SMS can email support@loveuno.com, and our staff will verify the number manually.')
            ->assertSee('收不到簡訊，可以寫信到'); // 人工認證只給收不到簡訊的會員（熊叔叔 2027-01-01）
        foreach (['/terms', '/privacy'] as $url) {
            $this->get($url)->assertOk()->assertSee('id="sms"', false)->assertSee('verification codes');
        }
    }

    public function test_changing_to_us_number_needs_consent_and_reopens_the_panel(): void
    {
        $u = User::factory()->create(['phone' => '0911222333', 'phone_verified_at' => now(), 'password' => Hash::make('secret-pass-1')]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $url = route('center.account', absolute: false);
        $data = ['phone_country' => '1', 'phone' => '2025550123', 'current_password' => 'secret-pass-1'];
        $this->actingAs($u)->from($url)->followingRedirects()->post('/phone/send', $data)->assertSee('id="sms_consent-error"', false)
            ->assertSeeInOrder(['id="phone-edit"', 'data-open="1"'], false);
        $this->actingAs($u)->post('/phone/send', $data + ['sms_consent' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sms_consents', ['user_id' => $u->id, 'source' => 'web:/center/account']);
        $this->assertSame('0911222333', $u->fresh()->phone);
    }

    public function test_consents_are_deleted_with_the_account(): void
    {
        $u = $this->newMember();
        \App\Support\SmsConsent::record($u, '+1-2025550123', 'web:/phone/verify');
        $keep = $this->newMember();
        \App\Support\SmsConsent::record($keep, '+1-2025550124', 'web:/phone/verify');
        \App\Support\AccountDeleter::delete($u, '測試', $u);
        $this->assertSame([$keep->id], \Illuminate\Support\Facades\DB::table('sms_consents')->pluck('user_id')->all());
    }
}
