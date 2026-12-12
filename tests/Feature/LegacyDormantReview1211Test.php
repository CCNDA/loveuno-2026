<?php

namespace Tests\Feature;

use App\Console\Commands\ImportLegacyExport;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 小雙 2026-12-11 重審 4c7a32a（匯入 × legacy:sync-activity 共寫 users.last_login_at）：
// ① syncLastLogin 擋未來時間 ② sync-activity 寫入時資料庫層再比一次（不倒退蓋掉）③ hideDormant 不把舊站搬來的登入當新版登入
class LegacyDormantReview1211Test extends TestCase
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

    public function test_import_ignores_future_legacy_login_date(): void
    {
        $u = User::factory()->create(['legacy_id' => 1000901, 'last_login_at' => '2026-12-01 10:00:00']);
        $this->assertFalse(ImportLegacyExport::syncLastLogin($u->id, ['login_date' => '2099-01-01 00:00:00']));
        $this->assertSame('2026-12-01 10:00:00', DB::table('users')->where('id', $u->id)->value('last_login_at'), '未來壞值不寫');
        $this->assertTrue(ImportLegacyExport::syncLastLogin($u->id, ['login_date' => now('Asia/Taipei')->subMinutes(5)->format('Y-m-d H:i:s')]), '正常值照寫');
    }

    // 模擬競態：sync-activity 讀完新版快照、開始掃舊站表的那一刻，會員剛好在新版登入
    public function test_sync_activity_does_not_roll_back_a_login_that_happened_after_its_snapshot(): void
    {
        $u = User::factory()->create(['legacy_id' => 1000911, 'last_login_at' => null]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        DB::table('profiles')->where('user_id', $u->id)->update(['content_updated_at' => null]);
        DB::connection('legacy')->statement("SET SESSION sql_mode = ''");
        DB::connection('legacy')->table('basic')->insert(['id' => 1000911, 'login_date' => '2026-12-09 21:15:00', 'modify_date' => '2026-12-09 21:15:00']);

        $raced = false;
        DB::listen(function ($q) use ($u, &$raced) {
            if ($raced || $q->connectionName !== 'legacy' || ! str_contains($q->sql, 'basic')) {
                return;
            }
            $raced = true;
            DB::table('users')->where('id', $u->id)->update(['last_login_at' => '2026-12-11 08:00:00']);        // 剛在新版登入
            DB::table('profiles')->where('user_id', $u->id)->update(['content_updated_at' => '2026-12-11 08:01:00']); // 剛在新版改資料
        });

        $this->artisan('legacy:sync-activity')->expectsOutputToContain('已改 最近登入 0 位、最近更新 0 位')->assertSuccessful();
        $this->assertTrue($raced, '競態真的有發生');
        $this->assertSame('2026-12-11 08:00:00', DB::table('users')->where('id', $u->id)->value('last_login_at'), '新版登入不被舊站較舊的值蓋掉');
        $this->assertSame('2026-12-11 08:01:00', DB::table('profiles')->where('user_id', $u->id)->value('content_updated_at'));
    }

    public function test_hide_dormant_does_not_count_legacy_login_copied_by_sync_as_new_site_login(): void
    {
        $legacyLogin = now('Asia/Taipei')->subYears(2)->addDay()->format('Y-m-d H:i:s');   // 兩年門檻邊上（舊站排程用天數算，跟 subYears(2) 可能差一天）
        $m = ['login_date' => $legacyLogin, 'dormant_mailed_at' => now('Asia/Taipei')->subHour()->format('Y-m-d H:i:s')];

        $this->assertTrue(ImportLegacyExport::hideDormant($legacyLogin, $m), 'last_login_at＝舊站搬來的值：不是新版登入，要藏');
        $this->assertFalse(ImportLegacyExport::hideDormant(now()->subDay()->format('Y-m-d H:i:s'), $m), '比舊站新、兩年內：新版登入過，不藏');
        $this->assertTrue(ImportLegacyExport::hideDormant(null, $m));
    }
}
