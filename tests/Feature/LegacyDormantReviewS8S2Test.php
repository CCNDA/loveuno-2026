<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 小布 2026-12-07 審 c8ed1cf 的建議：
// S8：舊站排進兩年通知之後、關閉之前，本人在新版改暱稱（回寫舊站 modify_date）→ 不能被當成「管理員動過」而停權
// S2：新版後台自己停的權，舊站狀態再怎麼變、解除，同步都不解
class LegacyDormantReviewS8S2Test extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        config(['loveuno.beta_audit' => true]);
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-s8s2-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    private function row(int $id, array $over = []): array
    {
        $row = array_merge([
            'legacy_id' => $id, 'status' => 2, 'complete1' => 1, 'check_status' => 0,
            'login_date' => '2023-06-01 20:00:00', 'modify_date' => '2023-06-01 20:05:00',
            'email' => "s{$id}@example.com", 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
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

    // 排程把他關掉：12/1 排入、12/3 寄出關閉；中間 12/2 10:00 舊站 modify_date 被改
    private function closed(int $id): array
    {
        return $this->row($id, ['status' => -1, 'complete1' => -1, 'check_status' => 3, 'modify_date' => '2026-12-02 10:00:00',
            'dormant_queued_at' => '2026-12-01 04:30:00', 'dormant_mailed_at' => '2026-12-03 05:30:00']);
    }

    public function test_s8_own_nickname_write_back_between_queue_and_close_is_not_admin(): void
    {
        $this->import([$this->row(1000501), $this->row(1000502)]);
        $a = $this->u(1000501);
        // 1000501：12/2 10:00 在新版改暱稱，legacy:push-outbox 回寫舊站（同一分鐘記 sent_at）
        DB::table('legacy_outbox')->insert(['model' => 'User', 'record_id' => (string) $a->id, 'action' => 'updated', 'payload' => '{}',
            'status' => 'sent', 'attempts' => 1, 'sent_at' => '2026-12-02 10:00:03', 'created_at' => '2026-12-02 09:59:50', 'updated_at' => '2026-12-02 10:00:03']);
        // 1000502：同一時間 modify_date 被改、但不是新版回寫（＝舊站管理員）

        $this->import([$this->closed(1000501), $this->closed(1000502)], update: true);
        $this->assertNull($this->u(1000501)->suspended_at, '本人回寫的不算管理員動過');
        $this->assertTrue($this->u(1000501)->legacy_dormant);
        $this->assertNotNull($this->u(1000502)->suspended_at, '對不到回寫：照舊當管理員封鎖');
        $this->assertFalse($this->u(1000502)->legacy_dormant);

        // 回寫在別的時間（差超過 5 分鐘）也不算
        $this->assertFalse(\App\Console\Commands\ImportLegacyExport::closedByDormantCron(
            array_merge($this->closed(1000501), ['modify_date' => '2026-12-02 11:00:00']), $a->id));
    }

    // 小布 2026-12-07 審 a7391a1 B2：舊站封鎖的人，新版管理員幫他改暱稱回寫（modify_date 對得到回寫）→ 下次同步不能因此解除封鎖
    public function test_b2_admin_rename_write_back_does_not_lift_legacy_block(): void
    {
        // 先是排程關閉（modify_date 早於排進佇列）→ 久未登入
        $blocked = fn (int $id, string $mod) => array_merge($this->closed($id), ['modify_date' => $mod]);
        $this->import([$blocked(1000521, '2026-11-30 10:00:00'), $blocked(1000522, '2026-11-30 10:00:00')]);
        $this->assertTrue($this->u(1000521)->legacy_dormant);
        $this->assertNull($this->u(1000521)->suspended_at);

        // 舊站管理員恢復（同步一次），再封鎖成 -1／-1：modify_date 在關閉（12/3）之後 → 管理員動的 → 停權
        $restored = fn (int $id) => array_merge($this->closed($id), ['status' => 2, 'complete1' => 1, 'modify_date' => '2026-12-04 09:00:00']);
        $this->import([$restored(1000521), $restored(1000522)], update: true);
        $this->assertFalse($this->u(1000521)->legacy_dormant);
        $this->import([$blocked(1000521, '2026-12-04 10:00:00'), $blocked(1000522, '2026-12-04 10:00:00')], update: true);
        $a = $this->u(1000521);
        $this->assertNotNull($a->suspended_at);
        $this->assertFalse($a->legacy_dormant);

        // 新版管理員幫 1000521 改暱稱，legacy:push-outbox 回寫舊站、寫 modify_date（同一分鐘記 sent_at）
        DB::table('legacy_outbox')->insert(['model' => 'User', 'record_id' => (string) $a->id, 'action' => 'updated', 'payload' => '{}',
            'status' => 'sent', 'attempts' => 1, 'sent_at' => '2026-12-05 10:00:03', 'created_at' => '2026-12-05 09:59:50', 'updated_at' => '2026-12-05 10:00:03']);
        $this->import([$blocked(1000521, '2026-12-05 10:00:00'), $blocked(1000522, '2026-12-05 10:00:00')], update: true);

        $a = $this->u(1000521);
        $this->assertNotNull($a->suspended_at, '管理員改暱稱的回寫不能解掉舊站封鎖');
        $this->assertFalse($a->legacy_dormant);
        $this->assertNotNull($this->u(1000522)->suspended_at, '對照：沒有回寫的照樣停權');
    }

    public function test_s2_sync_never_lifts_suspension_made_in_new_site_admin(): void
    {
        $this->import([$this->row(1000511, ['status' => -1, 'complete1' => -1, 'check_status' => 3,
            'dormant_queued_at' => '2025-01-03 04:30:00', 'dormant_mailed_at' => '2025-01-03 05:30:00', 'modify_date' => '2023-06-01 20:05:00'])]);
        $u = $this->u(1000511);
        $this->assertTrue($u->legacy_dormant);

        $admin = User::factory()->create(['name' => '管理員', 'is_admin' => true]);
        Profile::create(['user_id' => $admin->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);
        $this->actingAs($admin)->post("/admin/members/{$u->id}/suspend", ['reason' => '新版後台停的', 'kind' => 'ban'])->assertRedirect();
        $this->assertNotNull($u->fresh()->suspended_at);
        auth()->logout();

        // 舊站：恢復、重新驗證、又被封鎖（-2）→ 同步；再解除（2）→ 同步
        $this->import([$this->row(1000511, ['status' => -2, 'complete1' => -1, 'modify_date' => '2026-12-06 10:00:00'])], update: true);
        $this->import([$this->row(1000511, ['status' => 2, 'complete1' => -1, 'modify_date' => '2026-12-06 11:00:00'])], update: true);
        $fresh = $u->fresh();
        $this->assertNotNull($fresh->suspended_at, '新版後台自己停的，同步不解');
        $this->assertSame('新版後台停的', $fresh->suspended_reason);
        $this->assertSame(2, $fresh->legacy_status, '舊站的值照樣記');

        // 新版後台解除後，舊站再停 → 那是舊站停的，舊站解除時同步照常解
        $this->actingAs($admin)->post("/admin/members/{$u->id}/unsuspend")->assertRedirect();
        auth()->logout();
        $this->assertNull($u->fresh()->suspended_at);
        $this->import([$this->row(1000511, ['status' => -2, 'complete1' => 1])], update: true);
        $this->assertNotNull($u->fresh()->suspended_at);
        $this->import([$this->row(1000511, ['status' => 2, 'complete1' => 1])], update: true);
        $this->assertNull($u->fresh()->suspended_at);
    }
}
