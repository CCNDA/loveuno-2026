<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 舊站最近登入／最近更新搬到新版（熊叔叔 12/10 TG「甲 照這樣修」；Asana 1221374392480982）
// 舊站的表在測試庫另建（utf8mb3，跟 BackfillLegacyExtrasTest 一樣），不碰舊站開發庫
class SyncLegacyActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $base = config('database.connections.' . config('database.default'));
        config(['database.connections.legacy' => array_merge($base, ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci', 'strict' => false])]);
        DB::purge('legacy');
        $l = DB::connection('legacy');
        $l->statement('DROP TABLE IF EXISTS `basic`');
        $l->statement("SET SESSION sql_mode = ''");
        $l->statement("CREATE TABLE basic (id INT PRIMARY KEY, login_date DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00', modify_date DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00') CHARSET utf8mb3");
    }

    protected function tearDown(): void
    {
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        parent::tearDown();
    }

    private function member(int $lid, ?string $login = null, ?string $content = null): User
    {
        $u = User::factory()->create(['legacy_id' => $lid, 'last_login_at' => $login]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        DB::table('profiles')->where('user_id', $u->id)->update(['content_updated_at' => $content]);   // 蓋掉 saving 寫的現在時間，當作匯入的狀態

        return $u;
    }

    private function legacy(array $rows): void
    {
        DB::connection('legacy')->statement("SET SESSION sql_mode = ''");
        DB::connection('legacy')->table('basic')->insert($rows);
    }

    private function times(User $u): array
    {
        return [
            DB::table('users')->where('id', $u->id)->value('last_login_at'),
            DB::table('profiles')->where('user_id', $u->id)->value('content_updated_at'),
        ];
    }

    public function test_copies_legacy_times_as_taipei_wall_time_dry_run_and_idempotent(): void
    {
        $a = $this->member(1000801);
        $this->legacy([['id' => 1000801, 'login_date' => '2026-12-09 21:15:00', 'modify_date' => '2026-11-30 08:00:01'],
            ['id' => 1999999, 'login_date' => '2026-12-09 21:15:00', 'modify_date' => '2026-12-09 21:15:00']]);   // 新版沒有的舊站會員：略過

        $this->artisan('legacy:sync-activity', ['--dry-run' => true])->expectsOutputToContain('要改 最近登入 1 位、最近更新 1 位')->assertSuccessful();
        $this->assertSame([null, null], $this->times($a), 'dry-run 不寫');

        $this->artisan('legacy:sync-activity')->expectsOutputToContain('已改 最近登入 1 位、最近更新 1 位')->assertSuccessful();
        $this->assertSame(['2026-12-09 21:15:00', '2026-11-30 08:00:01'], $this->times($a), '台北牆上時間原樣寫');
        $this->artisan('legacy:sync-activity')->expectsOutputToContain('已改 最近登入 0 位、最近更新 0 位')->assertSuccessful();
        $this->assertSame(0, DB::table('legacy_outbox')->count(), '不排回寫');
    }

    public function test_newer_beta_values_win_and_bad_legacy_values_are_skipped(): void
    {
        $newer = $this->member(1000811, '2026-12-10 09:00:00', '2026-12-10 09:30:00');
        $zero = $this->member(1000812, '2026-12-01 10:00:00', '2026-12-01 10:00:00');
        $future = $this->member(1000813);
        $gone = $this->member(1000814);
        DB::table('users')->where('id', $gone->id)->update(['deleted_at' => now()]);
        $this->legacy([
            ['id' => 1000811, 'login_date' => '2026-12-09 21:15:00', 'modify_date' => '2026-12-09 21:15:00'],
            ['id' => 1000812, 'login_date' => '0000-00-00 00:00:00', 'modify_date' => '0000-00-00 00:00:00'],
            ['id' => 1000813, 'login_date' => '2099-01-01 00:00:00', 'modify_date' => '2099-01-01 00:00:00'],
            ['id' => 1000814, 'login_date' => '2026-12-09 21:15:00', 'modify_date' => '2026-12-09 21:15:00'],
        ]);

        $this->artisan('legacy:sync-activity')->expectsOutputToContain('已改 最近登入 0 位、最近更新 0 位')->assertSuccessful();
        $this->assertSame(['2026-12-10 09:00:00', '2026-12-10 09:30:00'], $this->times($newer), '新版比較新：不被舊站蓋掉');
        $this->assertSame(['2026-12-01 10:00:00', '2026-12-01 10:00:00'], $this->times($zero), '0000-00-00 不搬');
        $this->assertSame([null, null], $this->times($future), '未來時間不搬');
        $this->assertSame([null, null], $this->times($gone), '已註銷的不動');
    }

    public function test_member_editing_on_site_sets_content_updated_at_but_timestamp_only_save_does_not(): void
    {
        $u = $this->member(1000821, null, '2026-11-23 10:00:00');
        $p = Profile::find($u->id);
        $this->actingAs($u);

        $p->touch();
        $this->assertSame('2026-11-23 10:00:00', $this->times($u)[1], '只動 updated_at 不算更新資料');

        $p->update(['job' => '老師']);
        $this->assertSame(now()->format('Y-m-d'), substr((string) $this->times($u)[1], 0, 10), '改了資料 → 今天');
    }

    public function test_admin_or_sync_editing_someone_else_does_not_count(): void
    {
        $u = $this->member(1000841, null, '2026-11-23 10:00:00');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin);
        Profile::find($u->id)->forceFill(['marital' => '已婚'])->save();   // 同 Admin/MemberAdminController 改婚姻狀態
        $this->assertSame('2026-11-23 10:00:00', $this->times($u)[1], '管理員改的不算會員的最近更新');

        auth()->logout();
        Profile::find($u->id)->update(['job' => '工程師']);   // 同步、排程：沒有登入者
        $this->assertSame('2026-11-23 10:00:00', $this->times($u)[1], '沒有登入者的不算');
    }

    public function test_member_page_shows_legacy_times(): void
    {
        $viewer = $this->member(1000831, now()->format('Y-m-d H:i:s'));
        $u = $this->member(1000832, now()->subDay()->format('Y-m-d H:i:s'), now()->subDays(3)->format('Y-m-d H:i:s'));

        $this->actingAs($viewer)->get(route('members.show', $u))->assertOk()
            ->assertSee('最近登入：昨天')->assertSee('最近更新：3 天前');
    }
}
