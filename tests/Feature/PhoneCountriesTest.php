<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\AccountDeleter;
use App\Support\Phone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

// 國碼選單補上其他國家；不寄簡訊的國家收下號碼、改人工認證（熊叔叔 2027-01-01 TG「那要補上去」）
class PhoneCountriesTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $set = []): User
    {
        $u = User::factory()->phoneUnverified()->create(['name' => '國外會員']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $u->forceFill($set)->save();

        return $u->fresh();
    }

    private function admin(): User
    {
        $a = User::factory()->create(['name' => '管理員']);
        $a->forceFill(['is_admin' => true])->save();

        return $a->fresh();
    }

    // 照畫面上的表單送（隱藏欄是管理員看到的那支號碼）
    private function approve(User $admin, User $u, ?string $seen = null)
    {
        if ($seen === null) {
            $html = $this->actingAs($admin)->get(route('admin.members.show', $u))->assertOk()->getContent();
            $seen = preg_match('/<input type="hidden" name="phone" value="([^"]*)">/', $html, $m) ? $m[1] : '';
        }

        return $this->actingAs($admin)->post(route('admin.members.phone-verify', $u), ['note' => 'WhatsApp 來訊號碼相同', 'phone' => $seen]);
    }

    public function test_numbers_are_saved_the_way_whatsapp_shows_them(): void
    {
        foreach ([
            ['225', '0712345678', '+225-0712345678'], ['225', '712345678', '+225-0712345678'], // 象牙海岸：0 要留
            ['229', '0195123456', '+229-0195123456'], ['242', '061234567', '+242-061234567'], ['241', '06031234', '+241-06031234'],
            ['7', '89161234567', '+7-9161234567'], ['7', '9161234567', '+7-9161234567'], // 俄羅斯：8 是國內字頭
            ['36', '06201234567', '+36-201234567'], ['36', '201234567', '+36-201234567'],
            ['375', '80294911911', '+375-294911911'], ['993', '866123456', '+993-66123456'], ['692', '12351234', '+692-2351234'],
            ['1', '12025550123', '+1-2025550123'], ['1', '2025550123', '+1-2025550123'],
            ['7', '812345678', '+7-812345678'], ['692', '1234567', '+692-1234567'], ['993', '81234567', '+993-81234567'], // 長度不是國內寫法：開頭那幾碼是號碼本身
            ['682', '71234', '+682-71234'], ['290', '5123', '+290-5123'], ['500', '51234', '+500-51234'], // 號碼本來就短
            ['34', '612345678', '+34-612345678'], ['39', '3123456789', '+39-3123456789'], ['44', '07400123456', '+44-7400123456'],
        ] as [$c, $in, $want]) {
            $this->assertSame([$want, null], Phone::normalize($c, $in), "{$c} {$in}");
        }
        // 多打一個 0 也是同一支（第二版審查抓到的）；整理過的再整理一次不會變
        foreach ([['1', '012025550123', '+1-2025550123'], ['7', '089161234567', '+7-9161234567'], ['36', '006201234567', '+36-201234567'], ['375', '8294911911', '+375-294911911'],
            ['370', '861234567', '+370-61234567'], ['52', '15512345678', '+52-5512345678'], ['54', '01123456789', '+54-91123456789'], ['54', '91123456789', '+54-91123456789']] as [$c, $in, $want]) {
            $this->assertSame([$want, null], Phone::normalize($c, $in), "{$c} {$in}");
            $this->assertSame($want, Phone::canonical($want));
        }
        // 拿掉字頭以後前面又是 0 的，也要再去一次；不管打什麼，整理過的再整理一次都要一樣（不然同一支可以存成兩種）
        foreach ([['7', '80912345678'], ['1', '10025550123'], ['36', '060123456'], ['375', '80294911911'], ['7', '8089161234567']] as [$c, $in]) {
            $n = Phone::normalize($c, $in)[0];
            $this->assertNotNull($n, "{$c} {$in}");
            $this->assertStringNotContainsString('-0', $n, "{$c} {$in}");
            $this->assertSame([$n, null], Phone::normalize($c, substr($n, strlen($c) + 2)), "{$c} {$in} 再整理一次");
        }
        $this->assertStringContainsString('共 10 碼', Phone::normalize('54', '0111523456789')[1]);
        $this->assertSame('國外的手機號碼請填 6～15 碼（不含國碼）。', Phone::normalize('34', '12345')[1]);
        $this->assertSame('國外的手機號碼請填 4～15 碼（不含國碼）。', Phone::normalize('682', '123')[1]);
    }

    // 跟 libphonenumber 的名冊比：每個國碼選單都有；每一國的手機範例，用國際寫法、國內寫法、加字頭、多打一個 0，
    // 存起來都只有一種，而且就是名冊的國際寫法。資料檔怎麼產生寫在檔頭
    public function test_every_country_in_the_registry_has_one_way_to_be_saved(): void
    {
        $codes = [];
        $n = 0;
        foreach (file(base_path('tests/fixtures/phone-variants.tsv'), FILE_IGNORE_NEW_LINES) as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            [$code, $region, $e164, $typed] = explode("\t", $line);
            $codes[$code] = true;
            $this->assertNotNull(Phone::countryName($code), "選單沒有 +{$code}（{$region}）");
            if ($typed === '' || $code === '886') { // 沒有手機範例；台灣照舊只收 09 開頭 10 碼
                continue;
            }
            [$saved, $error] = Phone::normalize($code, $typed);
            $this->assertSame("+{$code}-{$e164}", $saved, "{$region} {$typed}：{$error}");
            $this->assertSame($saved, Phone::canonical($saved), "{$region} {$typed}");
            $n++;
        }
        $this->assertGreaterThan(600, $n);
        $menu = array_merge(...array_map(fn ($g) => array_map('strval', array_keys($g)), array_values(Phone::countryOptions())));
        $this->assertEqualsCanonicalizing(array_map('strval', array_keys($codes)), $menu, '選單跟名冊的國碼一樣多');
    }

    // 每個國家和地區都要在畫面的選單上找得到自己的名字，選了就是對的國碼；跟別國共用國碼的（百慕達、關島、根西島…）也一樣
    public function test_every_region_is_listed_by_name(): void
    {
        $menu = function (string $html): array {
            $this->assertSame(1, preg_match('#<select id="phone_country".*?</select>#s', $html, $m));
            preg_match_all('#<option value="(\d+)"([^>]*)>([^<]+) \+(\d+)</option>#u', $m[0], $o, PREG_SET_ORDER);

            return $o;
        };
        $u = $this->member();
        $options = $menu($this->actingAs($u)->get('/phone/verify')->assertOk()->getContent());
        $names = [];
        foreach ($options as [, $value, , $label, $shown]) {
            $this->assertSame($value, $shown, $label);
            foreach (explode('／', html_entity_decode($label)) as $name) {
                $this->assertArrayNotHasKey($name, $names, "{$name} 列了兩次");
                $names[$name] = $value;
            }
        }

        $registry = [];
        foreach (file(base_path('tests/fixtures/phone-variants.tsv'), FILE_IGNORE_NEW_LINES) as $line) {
            if (! str_starts_with($line, '#')) {
                [$code, $region] = explode("\t", $line);
                $registry[$region] = $code;
            }
        }
        $want = [];
        foreach (file(base_path('tests/fixtures/phone-region-names.tsv'), FILE_IGNORE_NEW_LINES) as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            [$code, $region, $name] = explode("\t", $line);
            $this->assertSame($registry[$region] ?? null, $code, $region);
            $this->assertSame($code, $names[$name] ?? null, "選單找不到 {$name}（{$region} +{$code}）");
            $want[$name] = $region;
        }
        $this->assertSame(count($registry), count($want), '名冊的每個地區都有名字');
        $this->assertSame([], array_diff_key($names, $want), '選單沒有名冊以外的名字');

        // 值一樣的有好幾項，預設選的只能有一項，就是主要那一國；會員中心的表單也一樣
        $u->forceFill(['phone_pending' => null])->save();
        $html = $this->actingAs($u->fresh())->withSession(['_old_input' => ['phone_country' => '1']])->get('/phone/verify')->getContent();
        $picked = array_values(array_filter($menu($html), fn ($o) => str_contains($o[2], 'selected')));
        $this->assertSame(['美國／加拿大'], array_column($picked, 3));
        $v = $this->member(['phone' => '0911222333', 'phone_verified_at' => now()->subMonth()]);
        $this->assertSame(count($options), count($menu($this->actingAs($v)->get('/center/account')->assertOk()->getContent())));
    }

    // 管理員核對的那支，跟按下去時會員填的要是同一支
    public function test_approval_is_refused_when_member_changed_the_number_meanwhile(): void
    {
        $admin = $this->admin();
        $u = $this->member(['phone_pending' => '+34-612345678']);
        $u->forceFill(['phone_pending' => '+34-699999999'])->save(); // 管理員打開頁面以後，會員換了一支
        $this->approve($admin, $u, '+34-612345678')->assertSessionHas('status', fn ($s) => str_contains($s, '沒有通過'));
        $this->assertSame([null, null], [$u->fresh()->phone, $u->fresh()->phone_verified_at]);
        $this->actingAs($admin)->post(route('admin.members.phone-verify', $u), ['note' => 'x'])->assertSessionHas('status', fn ($s) => str_contains($s, '沒有通過')); // 沒帶號碼也不行
        $this->assertNull($u->fresh()->phone_verified_at);
        $this->approve($admin, $u)->assertSessionHas('status', fn ($s) => str_contains($s, '已經手動通過'));
        $this->assertSame('+34-699999999', $u->fresh()->phone);
    }

    // 以前想換、但沒有換成的號碼，到期時清掉：不會幾個月後突然拿它來認證
    public function test_abandoned_number_is_dropped_when_verification_expires(): void
    {
        $admin = $this->admin();
        foreach (['home', 'command', 'admin'] as $how) {
            $n = '09' . random_int(10000000, 99999999);
            $u = $this->member(['phone' => $n, 'phone_verified_at' => now()->subMonths(13), 'phone_pending' => '+34-612345678']);
            if ($how === 'home') {
                $this->actingAs($u)->get('/')->assertRedirect('/phone/verify');
                $this->actingAs($u->fresh())->get('/phone/verify')->assertSee($n)->assertDontSee('612345678');
            } elseif ($how === 'command') {
                $this->artisan('phone:expire')->assertSuccessful();
            }
            $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee("之前認證過的號碼：{$n}");
            $this->approve($admin, $u);
            $this->assertSame([$n, null], [$u->fresh()->phone, $u->fresh()->phone_pending], $how);
            $this->assertTrue($u->fresh()->hasValidPhone());
        }
    }

    public function test_menu_has_common_first_then_regions_without_duplicates(): void
    {
        $groups = Phone::countryOptions();
        $this->assertSame('常用', array_key_first($groups));
        $this->assertSame([886, 852, 853, 86, 65], array_slice(array_keys($groups['常用']), 0, 5));
        $codes = array_merge(...array_map('array_keys', array_values($groups)));
        $this->assertSame(count($codes), count(array_unique($codes)));
        $this->assertGreaterThan(200, count($codes));
        foreach ($groups as $g) {
            foreach ($g as $code => $label) {
                $this->assertMatchesRegularExpression('/^\D+ \+' . $code . '$/u', $label);
                $mobile = [886 => '0912345678', 54 => '1123456789'][$code] ?? '61234567'; // 每個國碼都填得進去；各國寫法另外測
                [$saved, $error] = Phone::normalize((string) $code, $mobile);
                $this->assertNull($error);
                $this->assertSame([(string) $code, ([225 => '0', 229 => '0', 241 => '0', 242 => '0', 54 => '9'][$code] ?? '') . $mobile], Phone::split($saved)); // 存起來拆得回來
            }
        }
        $html = $this->actingAs($this->member())->get('/phone/verify')->assertOk()->getContent();
        $this->assertStringContainsString('<optgroup label="歐洲">', $html);
        $this->assertMatchesRegularExpression('#<option value="34"\s*>西班牙 \+34</option>#', $html);
        $this->assertMatchesRegularExpression('#<option value="886"\s+selected>台灣 \+886</option>#', $html);
    }

    public function test_country_without_sms_keeps_number_and_shows_whatsapp(): void
    {
        $u = $this->member(['legacy_id' => 1020299]);
        Log::spy();
        foreach (['34' => '612345678', '49' => '15112345678', '853' => '61234567', '33' => '612345678', '64' => '211234567'] as $c => $n) {
            $this->actingAs($u->fresh())->post('/phone/send', ['phone_country' => (string) $c, 'phone' => $n])->assertSessionHasNoErrors()->assertRedirect('/phone/verify');
            $this->assertSame("+{$c}-{$n}", $u->fresh()->phone_pending);
            $this->assertNull($u->fresh()->phone_code_hash);
            $this->actingAs($u->fresh())->get('/phone/verify')->assertOk()->assertSee('請用 WhatsApp 完成認證')->assertSee("+{$c}-{$n}")
                ->assertSee('1020299')->assertSee('+886 981-454-265')->assertSee('https://wa.me/886981454265?text=', false)
                ->assertDontSee('已經用簡訊寄到')->assertDontSee('輸入認證碼')->assertDontSee('下一步：請驗證您的手機');
        }
        Log::shouldNotHaveReceived('info');
        $this->actingAs($u->fresh())->get('/members')->assertRedirect('/phone/verify'); // 還沒認證，不能用會員頁

        // 打錯了可以重填
        $this->actingAs($u->fresh())->post('/phone/reset')->assertRedirect('/phone/verify');
        $this->assertNull($u->fresh()->phone_pending);
        $this->actingAs($u->fresh())->get('/phone/verify')->assertSee('寄認證碼')->assertDontSee('請用 WhatsApp 完成認證');
    }

    // 大陸多半連不上 WhatsApp：改人工認證以後，那一頁請他傳簡訊或寫信（小秘 2027-01-02）
    public function test_country_without_whatsapp_is_asked_to_text_or_mail(): void
    {
        config(['loveuno.sms_countries' => ['886']]); // 大陸從清單拿掉
        $u = $this->member();
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '86', 'phone' => '13800138000'])->assertSessionHasNoErrors();
        $this->actingAs($u->fresh())->get('/phone/verify')->assertOk()->assertSee('請傳簡訊完成認證')->assertSee('+86-13800138000')->assertSee('+886 981-454-265')
            ->assertSee('support@loveuno.com')->assertDontSee('WhatsApp')->assertDontSee('wa.me', false);

        config(['loveuno.no_whatsapp_countries' => []]);
        $this->actingAs($u->fresh())->get('/phone/verify')->assertSee('請用 WhatsApp 完成認證');
    }

    public function test_countries_with_sms_still_send(): void
    {
        Log::spy();
        foreach (['886' => '0912345678', '852' => '91234567', '81' => '9012345678', '1' => '2025550123'] as $c => $n) {
            $u = $this->member();
            $this->actingAs($u)->post('/phone/send', ['phone_country' => (string) $c, 'phone' => $n])->assertSessionHasNoErrors();
            $this->assertNotNull($u->fresh()->phone_code_hash);
            $this->actingAs($u->fresh())->get('/phone/verify')->assertSee('已經用簡訊寄到');
        }
        Log::shouldHaveReceived('info')->times(4);
    }

    public function test_opening_a_country_only_needs_config(): void
    {
        $u = $this->member();
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '34', 'phone' => '612345678']);
        config(['loveuno.sms_countries' => ['886', '34']]);
        $this->actingAs($u->fresh())->get('/phone/verify')->assertDontSee('請用 WhatsApp 完成認證')->assertSee('寄認證碼'); // 開通以後回到填號碼
        $this->actingAs($u->fresh())->post('/phone/send', ['phone_country' => '34', 'phone' => '612345678'])->assertSessionHasNoErrors();
        $this->assertNotNull($u->fresh()->phone_code_hash);
    }

    public function test_admin_approves_and_one_phone_one_account(): void
    {
        $admin = $this->admin();
        $u = $this->member();
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee('他還沒填過號碼');
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '34', 'phone' => '612345678']);
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee('+34-612345678')->assertDontSee('他還沒填過號碼');
        $this->approve($admin, $u);
        $f = $u->fresh();
        $this->assertSame(['+34-612345678', null], [$f->phone, $f->phone_pending]);
        $this->assertTrue($f->hasValidPhone());

        // 第二個帳號用同一支（多打一個 0 也算同一支）：擋下，後台看得到時間和國碼，不記號碼
        $b = $this->member();
        $this->actingAs($b)->post('/phone/send', ['phone_country' => '34', 'phone' => '0612345678'])->assertSessionHasErrors('phone');
        $this->assertSame('34', $b->fresh()->phone_taken_country);
        $this->assertTrue($b->fresh()->phone_taken_at->isToday());
        $this->assertStringNotContainsString('612345678', json_encode($b->fresh()->getAttributes()));
        $this->actingAs($admin)->get(route('admin.members.show', $b))->assertSee('已經用在別的帳號，被擋下來')->assertSee('（+34）')->assertDontSee('612345678');
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertDontSee('被擋下來');
    }

    // 已經認證過的人換成不寄簡訊的國家的號碼：原本的照舊有效，同工核對後才換
    public function test_verified_member_changes_to_country_without_sms(): void
    {
        $admin = $this->admin();
        $u = $this->member(['phone' => '0911222333', 'phone_verified_at' => now()->subMonth()]);
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '34', 'phone' => '612345678'])->assertSessionHasErrors('current_password');
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '34', 'phone' => '612345678', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('0911222333', $u->fresh()->phone);
        $this->assertTrue($u->fresh()->hasValidPhone());
        $this->actingAs($u->fresh())->get('/phone/verify')->assertOk()->assertSee('原本的號碼照舊有效');
        $this->actingAs($u->fresh())->get('/center/account')->assertOk()->assertSee('還在等人工認證')->assertSee('看怎麼完成，或取消');
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee('他想換成：+34-612345678')->assertSee('手動通過手機認證');
        $this->approve($admin, $u);
        $this->assertSame('+34-612345678', $u->fresh()->phone);
        $this->assertTrue($u->fresh()->phone_verified_at->isToday());

        // 想換的號碼已經是別人的：什麼都不改
        $c = $this->member(['phone' => '0911222444', 'phone_verified_at' => now()->subMonth(), 'phone_pending' => '+34-612345678']);
        $this->approve($admin, $c, '+34-612345678')->assertSessionHas('status', fn ($s) => str_contains($s, '沒有通過：這個號碼已經是別的帳號'));
        $this->assertSame(['0911222444', now()->subMonth()->toDateString()], [$c->fresh()->phone, $c->fresh()->phone_verified_at->toDateString()]);

        // 沒有要換的、還有效的：照舊說不用再通過
        $d = $this->member(['phone' => '0911222555', 'phone_verified_at' => now()->subMonth(), 'phone_pending' => '0911222666']);
        $this->approve($admin, $d)->assertSessionHas('status', fn ($s) => str_contains($s, '還有效'));
        $this->assertSame('0911222555', $d->fresh()->phone);
    }

    // 滿 12 個月要重新認證、號碼是不寄簡訊的國家（或選單沒有的國碼）
    public function test_expired_member_with_foreign_number(): void
    {
        $admin = $this->admin();
        $u = $this->member(['phone' => '+49-15112345678', 'phone_verified_at' => now()->subMonths(13)]);
        $this->actingAs($u)->get('/')->assertRedirect('/phone/verify'); // 過期了，打首頁就被帶來重新認證
        $this->actingAs($u->fresh())->get('/phone/verify')->assertOk()->assertSee('value="49" selected', false)->assertSee('15112345678');
        $this->actingAs($u->fresh())->post('/phone/send', ['phone_country' => '49', 'phone' => '15112345678'])->assertSessionHasNoErrors();
        $this->approve($admin, $u);
        $this->assertSame(['+49-15112345678', null], [$u->fresh()->phone, $u->fresh()->phone_pending]);
        $this->assertTrue($u->fresh()->hasValidPhone());

        $x = $this->member(['phone' => '+999-15112345', 'phone_verified_at' => now()->subMonths(13)]);
        $this->actingAs($x)->get('/')->assertRedirect('/phone/verify');
        $this->actingAs($x->fresh())->get('/phone/verify')->assertOk()->assertDontSee('value="999"', false);
        $this->actingAs($x->fresh())->post('/phone/send', ['phone_country' => '', 'phone' => '15112345'])->assertSessionHasErrors('phone_country');
    }

    // 註銷時，被擋下的紀錄跟號碼一起清掉
    public function test_deleting_account_clears_phone_taken_record(): void
    {
        $u = $this->member(['phone_pending' => '+34-612345678']);
        $u->forceFill(['phone_taken_at' => now(), 'phone_taken_country' => '34'])->save();
        AccountDeleter::delete($u, '測試', $this->admin());
        $u = User::withoutGlobalScopes()->find($u->id);
        $this->assertSame([null, null, null], [$u->phone_pending, $u->phone_taken_at, $u->phone_taken_country]);
    }

    // 舊號碼到期、填了新號碼等人工；核對的時候新號碼被別的帳號先認證走了：不能變成舊號碼通過（小鹿 2027-01-02 審查）
    public function test_expired_old_number_is_not_passed_when_new_one_was_taken(): void
    {
        $admin = $this->admin();
        $u = $this->member(['phone' => '0911222333', 'phone_verified_at' => null, 'phone_pending' => '+34-612345678']);
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee('+34-612345678');
        $b = $this->member(['phone' => '+34-612345678', 'phone_verified_at' => now()]);
        $before = $u->fresh()->getAttributes();
        $this->approve($admin, $u, '+34-612345678')->assertSessionHas('status', fn ($s) => str_contains($s, '沒有通過：這個號碼已經是別的帳號'));
        $this->assertSame($before, $u->fresh()->getAttributes());
        $this->assertFalse($u->fresh()->hasValidPhone());
        $this->assertTrue($b->fresh()->hasValidPhone());

        // 對照：沒有被別人用掉，通過的就是核對的那支
        $c = $this->member(['phone' => '0911222444', 'phone_verified_at' => null, 'phone_pending' => '+34-699999999']);
        $this->approve($admin, $c, '+34-699999999')->assertSessionHas('status', fn ($s) => str_contains($s, '已經手動通過'));
        $this->assertSame(['+34-699999999', null, true], [$c->fresh()->phone, $c->fresh()->phone_pending, $c->fresh()->hasValidPhone()]);
    }

    // 認證到期、排程還沒清掉的時候就送出新號碼：新號碼要留著，後台核對、通過的也是這支，跟排程先跑後跑無關
    public function test_new_number_sent_right_after_expiry_is_kept(): void
    {
        $admin = $this->admin();
        foreach (['排程沒跑', '排程後來才跑'] as $i => $how) {
            $u = $this->member(['phone' => '091122233' . $i, 'phone_verified_at' => now()->subMonths(13)]);
            $this->actingAs($u)->post('/phone/send', ['phone_country' => '34', 'phone' => '61234567' . $i])->assertSessionHasNoErrors();
            if ($i) {
                $this->artisan('phone:expire')->assertSuccessful();
            }
            $this->actingAs($u->fresh())->get('/phone/verify')->assertSee('+34-61234567' . $i);
            $this->actingAs($admin)->get(route('admin.members.show', $u))->assertSee('+34-61234567' . $i);
            $this->approve($admin, $u);
            $this->assertSame(['+34-61234567' . $i, null], [$u->fresh()->phone, $u->fresh()->phone_pending], $how);
            $this->assertTrue($u->fresh()->hasValidPhone(), $how);
        }
    }

    // 以前存的寫法換成現在的寫法，查重複才對得上；換過去會撞號就整個停下
    public function test_old_stored_numbers_are_rewritten_or_stop_on_clash(): void
    {
        $file = require database_path('migrations/2027_01_02_000003_rewrite_phones_to_current_format.php');
        $old = $this->member(['phone' => '+1-12025550123', 'phone_verified_at' => now()]);
        $wait = $this->member(['phone_pending' => '+1-12025550199']);
        $keep = $this->member(['phone' => '0911222333', 'phone_verified_at' => now()]);
        $hk = $this->member(['phone' => '+852-91234567', 'phone_verified_at' => now()]);
        $file->up();
        $this->assertSame(['+1-2025550123', '+1-2025550199', '0911222333', '+852-91234567'], [$old->fresh()->phone, $wait->fresh()->phone_pending, $keep->fresh()->phone, $hk->fresh()->phone]);
        $this->assertTrue($old->fresh()->hasValidPhone());
        foreach (['2025550123', '12025550123'] as $n) { // 第二個帳號用哪種寫法都擋得住
            $this->actingAs($this->member())->post('/phone/send', ['phone_country' => '1', 'phone' => $n])->assertSessionHasErrors('phone');
        }

        $a = $this->member(['phone' => '+1-13035550100', 'phone_verified_at' => now()]);
        $b = $this->member(['phone' => '+1-3035550100', 'phone_verified_at' => now()]);
        $c = $this->member(['phone_pending' => '+1-14045550100']);
        try {
            $file->up();
            $this->fail('撞號應該停下');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression("/會員編號 {$a->id} 和 \d+）/", $e->getMessage());
            $this->assertStringNotContainsString('3035550100', $e->getMessage());
        }
        $this->assertSame(['+1-13035550100', '+1-3035550100', '+1-14045550100'], [$a->fresh()->phone, $b->fresh()->phone, $c->fresh()->phone_pending]);
    }
}
