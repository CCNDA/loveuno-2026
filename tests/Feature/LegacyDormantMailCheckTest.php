<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 小布 2026-12-07 審 febf5c2：
// - -1／-1 不一定是排程關的（會員自己關閉檔案也寫 complete1=-1）→ 要有已寄出的兩年通知、之後沒被管理員動過才算久未登入
// - 公測期間新版登入不寫回舊站 login_date，舊站排程照樣關人 → 新版最近登入過的不藏
// - 「記住我」cookie 自動登入也要記 last_login_at、清掉隱藏（改掛 Login 事件）
class LegacyDormantMailCheckTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-dmail-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    // 舊站排程關的典型：兩年前最後登入，2025-01-03 04:30 排進佇列、05:30 寄出並關閉；$over 的 null 值＝匯出檔沒有那個鍵
    private function row(int $id, array $over = []): array
    {
        $row = array_merge([
            'legacy_id' => $id, 'status' => -1, 'complete1' => -1, 'check_status' => 3,
            'login_date' => '2022-12-30 20:00:00', 'modify_date' => '2022-12-30 20:05:00',
            'dormant_queued_at' => '2025-01-03 04:30:00', 'dormant_mailed_at' => '2025-01-03 05:30:00',
            'email' => "m{$id}@example.com", 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
            'nickname' => "會員{$id}", 'gender' => '女', 'birth_year' => 1990, 'live_place' => '', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => null, 'photo' => null,
        ], $over);

        return array_filter($row, fn ($v) => $v !== null);
    }

    private function import(array $rows, bool $update = false): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => $rows], JSON_UNESCAPED_UNICODE));
        $this->artisan('legacy:import-export', ['dir' => $this->dir] + ($update ? ['--update-from-legacy' => true] : []))->assertSuccessful();
    }

    private function u(int $id): User
    {
        return User::withoutGlobalScopes()->where('legacy_id', $id)->firstOrFail();
    }

    public function test_minus_one_pair_needs_cron_mail_record_and_no_admin_change_afterwards(): void
    {
        $this->import([
            $this->row(1000401),                                                                    // 排程關的：久未登入
            $this->row(1000402, ['dormant_queued_at' => null, 'dormant_mailed_at' => null]),        // ① 自己關檔→改 email→被封鎖：沒有通知紀錄
            $this->row(1000403, ['modify_date' => '2026-12-02 10:00:00']),                          // ② 關閉後被管理員恢復又封鎖（12/1 起會寫 modify_date）
            $this->row(1000404, ['modify_date' => '2025-01-03 05:00:00']),                          // ③ 排進佇列後、關閉前被管理員封鎖（他自己沒登入）
            $this->row(1000405, ['login_date' => '2025-01-03 04:50:00', 'modify_date' => '2025-01-03 04:55:00']), // 排進佇列後他自己登入改了資料，還是被排程關（舊站的老毛病）
        ]);

        $this->assertNull($this->u(1000401)->suspended_at);
        $this->assertTrue($this->u(1000401)->legacy_dormant);
        foreach ([1000402, 1000403, 1000404] as $id) {
            $this->assertNotNull($this->u($id)->suspended_at, "{$id} 是管理員封鎖，要停權");
            $this->assertFalse($this->u($id)->legacy_dormant);
        }
        $this->assertNull($this->u(1000405)->suspended_at, '他自己動的，不是管理員');
        $this->assertTrue($this->u(1000405)->legacy_dormant);
    }

    // 擋項：新版最近登入過的人，舊站排程把他關掉（2 → -1／-1）後同步，不藏、也不停權
    public function test_recent_new_site_login_is_not_hidden_when_legacy_closes_him(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->import([$this->row(1000411, ['status' => 2, 'complete1' => 1, 'dormant_queued_at' => null, 'dormant_mailed_at' => null])]);
        $this->post('/login', ['email' => 'm1000411@example.com', 'password' => 'old-pass'])->assertRedirect();
        $this->post('/logout');
        $this->assertNotNull($this->u(1000411)->last_login_at);

        // 舊站 login_date 還是兩年前（新版登入不會寫回），排程關掉了
        $this->import([$this->row(1000411, ['dormant_queued_at' => now('Asia/Taipei')->subDay()->format('Y-m-d H:i:s'),
            'dormant_mailed_at' => now('Asia/Taipei')->subHours(2)->format('Y-m-d H:i:s')])], update: true);
        $u = $this->u(1000411);
        $this->assertSame(-1, $u->legacy_status);
        $this->assertTrue($u->legacy_dormant);
        $this->assertNull($u->suspended_at);
        $this->assertFalse($u->legacy_dormant_hidden, '今天才在新版登入，不藏');
    }

    // 久未登入的人回來在新版改暱稱 → 回寫舊站、更新 modify_date（在關閉之後）。同步不能因此改判成封鎖而停權
    public function test_nickname_write_back_does_not_turn_dormant_into_ban(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->import([$this->row(1000421)]);
        $this->assertTrue($this->u(1000421)->legacy_dormant);

        $this->import([$this->row(1000421, ['nickname' => '新暱稱', 'modify_date' => '2026-12-06 09:00:00'])], update: true);
        $u = $this->u(1000421);
        $this->assertNull($u->suspended_at);
        $this->assertTrue($u->legacy_dormant);
    }

    // 擋項：「記住我」cookie 自動登入也記 last_login_at、清掉隱藏
    public function test_remember_cookie_login_clears_hidden_and_records_last_login(): void
    {
        $u = User::factory()->create(['remember_token' => str_repeat('r', 60), 'legacy_id' => 1000431, 'legacy_status' => -1,
            'legacy_dormant' => true, 'legacy_dormant_hidden' => true]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);
        $this->assertNull($u->last_login_at);

        $cookie = Auth::guard('web')->getRecallerName();
        $this->withCookie($cookie, $u->id . '|' . $u->remember_token . '|' . $u->getAuthPassword())->get('/center/account')->assertRedirect(route('verification.notice')); // 太久沒登入，先重新驗證信箱（熊叔叔 2027-01-02）
        $this->assertAuthenticatedAs($u);
        $fresh = $u->fresh();
        $this->assertTrue($fresh->legacy_dormant_hidden); // 信箱重新驗證好才出現
        $this->assertNotNull($fresh->last_login_at);
    }

    // 停權的人密碼對也會觸發 Login 事件，但會被登出：不算登入
    public function test_suspended_login_attempt_does_not_record_login(): void
    {
        $u = User::factory()->create(['email' => 'ban@example.com', 'password' => 'pw-12345678', 'suspended_at' => now(), 'is_active' => false,
            'legacy_dormant_hidden' => true]);
        $this->post('/login', ['email' => 'ban@example.com', 'password' => 'pw-12345678'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertNull($u->fresh()->last_login_at);
        $this->assertTrue($u->fresh()->legacy_dormant_hidden);
    }
}
