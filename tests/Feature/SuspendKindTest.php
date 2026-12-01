<?php

namespace Tests\Feature;

use App\Console\Commands\ImportLegacyExport;
use App\Http\Middleware\LogoutSuspended;
use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 停權分兩種：停用（帳號有問題，hold）／停權（違規，ban），並跟舊站同步（熊叔叔 2026-12-01 TG；Asana 1221039372540239）
class SuspendKindTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true, 'loveuno.beta_invite_only' => false]);
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-hold-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    private function member(string $name = '會員', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    private function export(int $lid, array $over = []): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => [array_merge([
            'legacy_id' => $lid, 'status' => 2, 'email' => "m{$lid}@example.com", 'password_hash' => password_hash('x', PASSWORD_BCRYPT),
            'nickname' => '同步會員', 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台中', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => '', 'photo' => null,
        ], $over)]], JSON_UNESCAPED_UNICODE));
    }

    // 測試裡 actingAs 過別人之後，要先回到沒登入的狀態再送登入表單（不然 /login 會被「已登入」擋掉，或驗到別人的身分）
    private function asGuest(): static
    {
        auth()->logout();
        $this->flushSession();

        return $this;
    }

    private function sync(): void
    {
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
    }

    public function test_hold_shows_account_problem_message_and_contact_link(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $held = $this->member('被停用的人');
        $other = $this->member('旁觀的會員');

        $this->actingAs($admin)->post("/admin/members/{$held->id}/suspend", ['reason' => '退信收不到', 'kind' => 'hold'])
            ->assertRedirect(route('admin.members.show', $held));
        $held->refresh();
        $this->assertNotNull($held->suspended_at);
        $this->assertSame('hold', $held->suspend_kind);
        $this->assertTrue($held->isOnHold());
        $this->assertFalse($held->is_active);
        $this->assertDatabaseHas('admin_actions', ['admin_id' => $admin->id, 'user_id' => $held->id, 'action' => 'suspend']);

        // 後台：看得到種類和原因
        $this->actingAs($admin)->get("/admin/members/{$held->id}")->assertOk()->assertSee('停用中（帳號有問題）')->assertSee('退信收不到')->assertSee('解除停用');
        $this->actingAs($admin)->get('/admin/members?filter=suspended')->assertSee('停用中（帳號有問題）');

        // 別的會員看他：一句說明，沒有個人資料、沒有原因
        $this->actingAs($other)->get("/members/{$held->id}")->assertNotFound()
            ->assertSee('此會員帳號有問題，已停用')->assertDontSee('退信收不到')->assertDontSee('被停用的人');

        // 已經登入的：下一個請求被登出，帶「帳號有問題」那一句
        $this->actingAs($held)->get('/diaries')->assertRedirect(route('login'))->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE_HOLD]);
        $this->assertGuest();

        // 登入：密碼對也不能登入，訊息是「帳號有問題」，頁面上有聯絡我們，沒有原因
        $this->asGuest()->post('/login', ['email' => $held->email, 'password' => 'password'])->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE_HOLD]);
        $this->assertGuest();
        // 跟著轉回登入頁，看畫面上真的印出什麼
        $page = $this->asGuest()->followingRedirects()->from('/login')->post('/login', ['email' => $held->email, 'password' => 'password'])->assertOk();
        $page->assertSee(LogoutSuspended::MESSAGE_HOLD);
        $page->assertSee('<a class="button button-secondary" href="' . route('contact') . '">聯絡我們</a>', false);
        $page->assertDontSee('退信收不到');
        $page->assertDontSee('已經被停權');
    }

    public function test_ban_keeps_original_wording_and_stays_hidden(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $bad = $this->member('違規的人');
        $legacyStyle = $this->member('沒帶種類');
        $other = $this->member('旁觀的會員');

        $this->actingAs($admin)->post("/admin/members/{$bad->id}/suspend", ['reason' => '騷擾其他會員', 'kind' => 'ban'])->assertRedirect();
        $this->actingAs($admin)->post("/admin/members/{$legacyStyle->id}/suspend", ['reason' => '垃圾帳號'])->assertRedirect(); // 沒帶 kind＝ban（原本的呼叫方式）
        $this->assertSame('ban', $bad->fresh()->suspend_kind);
        $this->assertSame('ban', $legacyStyle->fresh()->suspend_kind);
        $this->assertFalse($bad->fresh()->isOnHold());

        $this->actingAs($admin)->get("/admin/members/{$bad->id}")->assertSee('停權中')->assertSee('解除停權')->assertDontSee('停用中（帳號有問題）');
        // 別人：照舊當作不存在，沒有「帳號有問題」那句
        $this->actingAs($other)->get("/members/{$bad->id}")->assertNotFound()->assertDontSee('此會員帳號有問題');
        $this->asGuest()->post('/login', ['email' => $bad->email, 'password' => 'password'])->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE]);
        $this->assertGuest();
        $this->asGuest()->followingRedirects()->from('/login')->post('/login', ['email' => $bad->email, 'password' => 'password'])
            ->assertSee(LogoutSuspended::MESSAGE)->assertDontSee('您的帳號有問題');
    }

    public function test_invalid_kind_is_rejected_and_unsuspend_clears_kind(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $u = $this->member('某會員');
        $this->actingAs($admin)->post("/admin/members/{$u->id}/suspend", ['reason' => '測試', 'kind' => 'delete'])
            ->assertSessionHasErrors('kind', null, 'suspend');
        $this->assertNull($u->fresh()->suspended_at);

        $this->actingAs($admin)->post("/admin/members/{$u->id}/suspend", ['reason' => '資料有問題', 'kind' => 'hold'])->assertRedirect();
        $this->actingAs($admin)->post("/admin/members/{$u->id}/unsuspend")->assertRedirect();
        $u->refresh();
        $this->assertNull($u->suspended_at);
        $this->assertNull($u->suspend_kind);
        $this->assertSame('', (string) $u->suspended_reason);
        $this->assertTrue($u->is_active);
        // 解除後：別人看得到、可以登入
        $this->asGuest()->post('/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($u);
    }

    public function test_hold_notice_not_shown_for_members_others_could_never_see(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $other = $this->member('旁觀的會員');
        $unverified = $this->member('沒驗證信箱的人', ['email_verified_at' => null]);
        $this->actingAs($admin)->post("/admin/members/{$unverified->id}/suspend", ['reason' => '資料有問題', 'kind' => 'hold'])->assertRedirect();
        // 本來別人就看不到的（信箱沒驗證）：不因為停用而透露有這個帳號
        $this->flushSession(); // 清掉管理員那一步留下的提示訊息（測試共用同一個 session；那句提示裡剛好有「此會員帳號有問題」）
        $res = $this->actingAs($other)->get("/members/{$unverified->id}");
        $res->assertNotFound();
        $this->assertStringNotContainsString('此會員帳號有問題', $res->getContent());
    }

    public function test_legacy_status_maps_to_kind(): void
    {
        foreach ([-11, -12, -13, -14, -15, -16] as $s) {
            $this->assertSame('suspended', ImportLegacyExport::statusKind($s));
            $this->assertSame('hold', ImportLegacyExport::suspendKind($s), "舊站 {$s} 是停用");
        }
        foreach ([-1, -2, -4, -6, -9, -10, -17, -100] as $s) {
            $this->assertSame('ban', ImportLegacyExport::suspendKind($s), "舊站 {$s} 不是停用");
        }
    }

    public function test_sync_from_legacy_holds_with_reason_then_releases(): void
    {
        $u = $this->member('同步會員', ['legacy_id' => 1000801, 'legacy_status' => 2, 'email' => 'm1000801@example.com', 'is_active' => true]);

        // 舊站停用（交友會員 2 → -12），原因「退信」
        $this->export(1000801, ['status' => -12, 'suspend_reason' => '退信']);
        $this->sync();
        $u->refresh();
        $this->assertNotNull($u->suspended_at);
        $this->assertSame('hold', $u->suspend_kind);
        $this->assertSame('退信', $u->suspended_reason);
        $this->assertFalse($u->is_active);
        $this->assertSame(-12, (int) $u->legacy_status);
        // 增量同步不改密碼（安全相關欄位不動），所以用原本的密碼試
        $this->asGuest()->post('/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE_HOLD]);

        // 舊站補改原因：跟著改
        $this->export(1000801, ['status' => -12, 'suspend_reason' => '退信（11/30 兩次）']);
        $this->sync();
        $this->assertSame('退信（11/30 兩次）', $u->fresh()->suspended_reason);

        // 舊站解除停用（-12 → 2）：新站也解除，原本是啟用的就回到啟用
        $this->export(1000801, ['status' => 2, 'suspend_reason' => '']);
        $this->sync();
        $u->refresh();
        $this->assertNull($u->suspended_at);
        $this->assertNull($u->suspend_kind);
        $this->assertSame('', (string) $u->suspended_reason);
        $this->assertTrue($u->is_active);
        $this->assertSame(2, (int) $u->legacy_status);
    }

    public function test_sync_legacy_block_is_ban_and_old_export_without_reason_still_works(): void
    {
        $u = $this->member('被封鎖的', ['legacy_id' => 1000802, 'legacy_status' => 2, 'email' => 'm1000802@example.com']);
        $this->export(1000802, ['status' => -2]); // 舊站封鎖；匯出檔沒有 suspend_reason 這個鍵（舊站還沒加欄位時的樣子）
        $this->sync();
        $u->refresh();
        $this->assertNotNull($u->suspended_at);
        $this->assertSame('ban', $u->suspend_kind);
        $this->assertSame('', (string) $u->suspended_reason);
        $this->asGuest()->post('/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE]);

        // 舊站：恢復之後改成停用 → 新站從停權變停用
        $this->export(1000802, ['status' => -12, 'suspend_reason' => '資料有問題']);
        $this->sync();
        $u->refresh();
        $this->assertSame('hold', $u->suspend_kind);
        $this->assertSame('資料有問題', $u->suspended_reason);
    }

    public function test_sync_does_not_release_suspension_made_in_new_site(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $u = $this->member('新站停的', ['legacy_id' => 1000803, 'legacy_status' => 2, 'email' => 'm1000803@example.com']);
        $this->actingAs($admin)->post("/admin/members/{$u->id}/suspend", ['reason' => '新站後台停的', 'kind' => 'hold'])->assertRedirect();
        auth()->logout();

        // 舊站狀態一直是 2：同步不可以把新站後台停的解掉
        $this->export(1000803, ['status' => 2]);
        $this->sync();
        $u->refresh();
        $this->assertNotNull($u->suspended_at, '新站後台停的，不會被舊站同步解除');
        $this->assertSame('hold', $u->suspend_kind);
        $this->assertSame('新站後台停的', $u->suspended_reason);
    }

    public function test_new_member_imported_already_on_hold(): void
    {
        $this->export(1000804, ['status' => -14, 'suspend_reason' => '待確認身分']);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $u = User::where('legacy_id', 1000804)->firstOrFail();
        $this->assertNotNull($u->suspended_at);
        $this->assertSame('hold', $u->suspend_kind);
        $this->assertSame('待確認身分', $u->suspended_reason);
        $this->assertFalse((bool) $u->is_active);
    }
}
