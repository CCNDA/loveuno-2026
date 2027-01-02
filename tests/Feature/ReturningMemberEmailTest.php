<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

// 兩年沒登入的人回來，要重新確認信箱（熊叔叔 2027-01-02 TG「兩年未登入的要重新認證電郵」）
class ReturningMemberEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->startOfSecond());
    }

    private function member(array $set): User
    {
        $u = User::factory()->create(['password' => Hash::make('pass-1234'), 'created_at' => now()->subYears(6)]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $u->forceFill($set + ['email_verified_at' => now()->subYears(5), 'legacy_id' => 1000000 + $u->id])->save();

        return $u->fresh();
    }

    private function login(User $u): void
    {
        $this->post('/login', ['email' => $u->email, 'password' => 'pass-1234'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertAuthenticatedAs($u);
    }

    public function test_away_over_two_years_must_confirm_email_again(): void
    {
        $u = $this->member(['last_login_at' => now()->subYears(2)->subSecond()]);
        $this->login($u);
        $this->assertNull($u->fresh()->email_verified_at);
        $this->assertTrue($u->fresh()->last_login_at->equalTo(now()));
        Notification::assertSentToTimes($u, VerifyEmail::class, 1);

        $this->get('/')->assertRedirect(route('verification.notice')); // 登入後第一頁就是這頁
        $this->get('/members')->assertRedirect(route('verification.notice'));
        $this->assertFalse($u->fresh()->isVisibleToOthers());
        $this->get(route('verification.notice'))->assertOk()->assertSee('歡迎回來！請先確認信箱')->assertSee('您很久沒有登入了')
            ->assertSee($u->email)->assertSee('改用另一個信箱')->assertSee(route('email.change'), false);

        // 還沒驗證就登出再登入：照樣要驗，不再自動寄一封
        $this->post('/logout');
        $this->login($u->fresh());
        $this->assertNull($u->fresh()->email_verified_at);
        Notification::assertSentToTimes($u, VerifyEmail::class, 1);
        $this->assertFalse($u->fresh()->isVisibleToOthers());
        $this->flushSession();
        $this->actingAs($u->fresh())->get(route('verification.notice'))->assertSee('歡迎回來！請先確認信箱')->assertSee('改用另一個信箱'); // 換一次登入，說明和換信箱都還在

        // 點信裡的連結就恢復，之後登入不用再驗
        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $u->id, 'hash' => sha1($u->email)]))->assertRedirect();
        $this->assertNotNull($u->fresh()->email_verified_at);
        $this->assertTrue($u->fresh()->isVisibleToOthers());
        $this->post('/logout');
        $this->login($u->fresh());
        $this->assertNotNull($u->fresh()->email_verified_at);
        Notification::assertSentToTimes($u, VerifyEmail::class, 1);
    }

    public function test_who_does_not_need_to_confirm_again(): void
    {
        $old = now()->subYears(3);
        $cases = [
            '剛好兩年' => ['last_login_at' => now()->subYears(2)],
            '上個月才登入' => ['last_login_at' => now()->subMonth()],
            '管理員' => ['last_login_at' => $old, 'is_admin' => true],
            '離開期間用忘記密碼設過新密碼' => ['last_login_at' => $old, 'password_changed_at' => now()->subMinute()],
            '從沒登入過但剛用忘記密碼' => ['last_login_at' => null, 'password_changed_at' => now()->subMinute(), 'legacy_id' => null],
            '新註冊第一次登入' => ['last_login_at' => null, 'legacy_id' => null],
        ];
        foreach ($cases as $why => $set) {
            $u = $this->member($set);
            $this->login($u);
            $this->assertNotNull($u->fresh()->email_verified_at, $why);
            Auth::logout();
        }
        $u = $this->member(['last_login_at' => $old]); // 寄歡迎紙條的協會帳號
        config(['loveuno.welcome_sender_id' => $u->id]);
        $this->login($u);
        $this->assertNotNull($u->fresh()->email_verified_at, '協會帳號');
        Auth::logout();
        config(['loveuno.welcome_sender_id' => 0]);
        Notification::assertNothingSent();

        // 對照：舊站搬來、從沒在新站登入過；離開以前換過密碼的，都要驗
        foreach ([['last_login_at' => null], ['last_login_at' => $old, 'password_changed_at' => $old->copy()->subYear()],
            ['last_login_at' => $old, 'password_changed_at' => $old->copy()->addMinutes(5)], // 離開那天在會員中心換過密碼，不算
        ] as $set) {
            $u = $this->member($set);
            $this->login($u);
            $this->assertNull($u->fresh()->email_verified_at);
            Notification::assertSentToTimes($u, VerifyEmail::class, 1);
            Auth::logout();
        }
    }

    public function test_bounced_address_gets_no_mail_and_suspended_is_untouched(): void
    {
        $u = $this->member(['last_login_at' => now()->subYears(3), 'email_bounced_at' => now()->subYear(), 'email_bounce_reason' => 'x']);
        $this->login($u);
        $this->assertNull($u->fresh()->email_verified_at);
        $this->get(route('verification.notice'))->assertSee('您的電子郵件收不到信')->assertSee('改用另一個信箱');
        Auth::logout();

        $s = $this->member(['last_login_at' => now()->subYears(3), 'suspended_at' => now()->subYear()]);
        $this->post('/login', ['email' => $s->email, 'password' => 'pass-1234'])->assertSessionHasErrors('email');
        $this->assertNotNull($s->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    // 退過信的會員，信箱那欄本來就是空的：兩年多沒登入回來，也要先藏起來，換好信箱、驗證過才出現
    public function test_long_away_member_whose_email_was_already_unverified_is_hidden_too(): void
    {
        foreach ([now()->subYears(3), null] as $last) {
            $u = $this->member(['last_login_at' => $last, 'is_active' => true]);
            $u->markEmailBounced('x'); // 用站上真的退信處理
            $u->refresh();
            $this->assertNull($u->email_verified_at);
            $this->assertFalse((bool) $u->legacy_dormant_hidden);
            $this->assertTrue($u->isVisibleToOthers(), '登入以前看得到（前提）');

            $this->login($u);
            $this->assertFalse($u->fresh()->isVisibleToOthers());
            $this->get(route('verification.notice'))->assertSee('您的電子郵件收不到信')->assertSee('改用另一個信箱');
            Auth::logout();
            $this->login($u->fresh()); // 第二次登入（這時最後登入是剛剛）也不會自己跑出來
            $this->assertFalse($u->fresh()->isVisibleToOthers());
            Auth::logout();

            // 別人真的打不開他的檔案
            $v = User::factory()->create();
            Profile::create(['user_id' => $v->id, 'gender' => '男', 'birth_year' => 1988]);
            $this->flushSession(); // 換一個人登入，不帶剛才那位的登入紀錄
            $this->actingAs($v)->get(route('members.show', $u))->assertNotFound();

            Auth::logout();
            $this->flushSession();
            $this->login($u->fresh());
            $u->forceFill(['email_pending' => $new = "new{$u->id}@example.com"])->save();
            $this->get(URL::temporarySignedRoute('email.change.confirm', now()->addHour(), ['user' => $u->id, 'hash' => sha1($new)]))->assertRedirect();
            $this->assertTrue($u->fresh()->isVisibleToOthers());
            Auth::logout();
            $this->flushSession();
            $this->actingAs($v)->get(route('members.show', $u))->assertOk();
            Auth::logout();
            $this->flushSession();
        }
        Notification::assertNotSentTo(User::all(), VerifyEmail::class);

        // 沒退信、只是從來沒驗證過的：一樣先藏起來，也不自動寄（登入後那一頁自己按重寄）
        $n = $this->member(['last_login_at' => now()->subYears(3), 'is_active' => true]);
        $n->forceFill(['email_verified_at' => null])->save();
        $this->flushSession();
        $this->login($n);
        $this->assertFalse($n->fresh()->isVisibleToOthers());
        $this->get(route('verification.notice'))->assertOk()->assertSee($n->email);
        Auth::logout();
        Notification::assertNotSentTo(User::all(), VerifyEmail::class);

        // 沒那麼久的（一年多）、信箱沒驗證：照舊，不會因為登入被藏起來
        $y = $this->member(['last_login_at' => now()->subMonths(15), 'email_verified_at' => null, 'is_active' => true]);
        $y->forceFill(['email_verified_at' => null])->save();
        $this->login($y);
        $this->assertTrue($y->fresh()->isVisibleToOthers());
    }

    public function test_hidden_member_reappears_only_after_email_is_confirmed(): void
    {
        $u = $this->member(['last_login_at' => now()->subYears(3), 'legacy_dormant_hidden' => true]);
        $this->login($u);
        $this->assertTrue($u->fresh()->legacy_dormant_hidden);
        $this->login($u->fresh()); // 再登入一次也一樣
        $this->assertTrue($u->fresh()->legacy_dormant_hidden);

        // 舊信箱不能用了：換信箱、點新信箱的確認信，也會重新出現
        $u->forceFill(['email_pending' => 'new-box@example.com'])->save();
        $this->get(URL::temporarySignedRoute('email.change.confirm', now()->addHour(), ['user' => $u->id, 'hash' => sha1('new-box@example.com')]))->assertRedirect();
        $this->assertSame('new-box@example.com', $u->fresh()->email);
        $this->assertFalse($u->fresh()->legacy_dormant_hidden);

        // 一年多沒登入藏起來的（不用重驗信箱）：登入就出現，跟以前一樣
        Auth::logout();
        $y = $this->member(['last_login_at' => now()->subMonths(15), 'legacy_dormant_hidden' => true]);
        $this->login($y);
        $this->assertFalse($y->fresh()->legacy_dormant_hidden);
        $this->assertNotNull($y->fresh()->email_verified_at);
    }

    public function test_remember_me_login_counts_too(): void
    {
        $u = $this->member(['last_login_at' => now()->subYears(3)]);
        event(new \Illuminate\Auth\Events\Login('web', $u, true));
        $this->assertNull($u->fresh()->email_verified_at);
    }

    public function test_returning_member_is_not_welcomed_as_new(): void
    {
        $me = $this->member(['last_login_at' => now(), 'phone_verified_at' => now(), 'phone' => '0911000001', 'profile_completed_at' => now()]);
        $me->profile->forceFill(['pref_gender' => '女'])->save();
        $old = $this->member(['name' => '老朋友回來', 'email_verified_at' => now(), 'phone_verified_at' => now(), 'phone' => '0911000002', 'profile_completed_at' => now()]);
        $new = $this->member(['name' => '真的新朋友', 'email_verified_at' => now(), 'phone_verified_at' => now(), 'phone' => '0911000003', 'profile_completed_at' => now()]);
        $new->forceFill(['created_at' => now()->subDay()])->save();
        $names = $this->actingAs($me)->get('/')->assertOk()->viewData('newcomers')->pluck('name')->all();
        $this->assertSame(['真的新朋友'], $names);
    }
}
