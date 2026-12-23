<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Q10 甲：legacy:apply-credentials（Asana 1221265817500786；小布 12/24 複審第 1 項）
// 照 tools/reconcile-credentials.sh --prepare 的順序產名單與覆蓋檔，舊站 basic 建在測試庫
class ApplyLegacyCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true, 'loveuno.beta_invite_only' => false]);
        $base = config('database.connections.' . config('database.default'));
        config(['database.connections.legacy' => array_merge($base, ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci', 'strict' => false])]);
        DB::purge('legacy');
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        DB::connection('legacy')->statement('CREATE TABLE basic (id INT PRIMARY KEY, email VARCHAR(50), password VARCHAR(50), nickname VARCHAR(20), status INT, modify_date TIMESTAMP NULL) CHARSET utf8mb3');
        $this->tmp = sys_get_temp_dir() . '/apply-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0700);
        mkdir("{$this->tmp}/backup", 0700);
        file_put_contents("{$this->tmp}/cnf", sprintf("[client]\nuser=\"%s\"\npassword=\"%s\"\nhost=%s\nport=%s\n", $base['username'], $base['password'], $base['host'], $base['port']));
    }

    protected function tearDown(): void
    {
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        array_map('unlink', glob("{$this->tmp}/backup/*"));
        rmdir("{$this->tmp}/backup");
        array_map('unlink', glob("{$this->tmp}/*.*") ?: []);
        @unlink("{$this->tmp}/cnf");
        rmdir($this->tmp);
        parent::tearDown();
    }

    private function member(int $lid, string $plain = 'OldPass-1'): User
    {
        $u = User::factory()->create(['legacy_id' => $lid, 'email' => "m{$lid}@example.org"]);
        DB::table('users')->where('id', $u->id)->update(['password' => password_hash($plain, PASSWORD_BCRYPT, ['cost' => 10])]);
        DB::connection('legacy')->table('basic')->insert(['id' => $lid, 'email' => "m{$lid}@example.org", 'password' => $plain, 'nickname' => '舊名', 'status' => 2]);

        return $u->fresh();
    }

    private function verify(string $in, bool $emit): string
    {
        $p = new Process(array_merge(['php', base_path('tools/legacy_verify_credentials.php'), "--cnf={$this->tmp}/cnf", '--db=' . config('database.connections.legacy.database'), "--in={$in}"], $emit ? ['--emit'] : []));
        $p->mustRun();
        $this->assertSame('', $p->getErrorOutput());

        return $p->getOutput();
    }

    // 照 --prepare：全部匯出 → 舊站端比 → 分類寫名單 → 只匯出名單 → 舊站端 --emit
    private function prepare(): void
    {
        $t = $this->tmp;
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$t}/hashes.tsv"]));
        file_put_contents("{$t}/result.tsv", $this->verify("{$t}/hashes.tsv", false));
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--result' => "{$t}/result.tsv", '--write-ids' => "{$t}/list.tsv"]));
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$t}/only.tsv", '--only' => "{$t}/list.tsv"]));
        file_put_contents("{$t}/emit.tsv", $this->verify("{$t}/only.tsv", true));
    }

    private function apply(array $opts = []): array
    {
        $code = Artisan::call('legacy:apply-credentials', ['list' => "{$this->tmp}/list.tsv", 'emit' => "{$this->tmp}/emit.tsv", '--backup-dir' => "{$this->tmp}/backup"] + $opts);

        return [$code, Artisan::output()];
    }

    private function freshBackup(): void
    {
        $db = config('database.connections.' . config('database.default') . '.database');
        file_put_contents("{$this->tmp}/backup/{$db}-20270101-090000.sql.gz", 'x');
    }

    private function scenario(): array
    {
        foreach ([1000101, 1000102, 1000103, 1000104, 1000105] as $lid) {
            $u[$lid] = $this->member($lid);
        }
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        DB::connection('legacy')->table('basic')->where('id', 1000102)->update(['password' => 'LegacyNew-102']);          // 舊站改密碼 → 覆蓋
        DB::connection('legacy')->table('basic')->where('id', 1000103)->update(['email' => 'legacy103@example.org']);     // 舊站改 email → 覆蓋
        DB::connection('legacy')->table('basic')->where('id', 1000104)->update(['password' => 'LegacyNew-104']);          // 舊站改密碼，但匯出後新版又改了 → 略過
        DB::connection('legacy')->table('basic')->where('id', 1000105)->update(['email' => 'm1000101@example.org']);      // 被別人占用：不在名單

        return $u;
    }

    public function test_dry_run_by_default_and_apply_writes_only_listed_rows(): void
    {
        $u = $this->scenario();
        $this->prepare();
        $this->assertSame("1000102\tpassword\n1000104\tpassword\n1000103\temail\n", file_get_contents("{$this->tmp}/list.tsv"));
        DB::table('users')->where('id', $u[1000104]->id)->update(['password' => Hash::make('BetaAfterExport-104')]); // 匯出後新版又變了
        $before = DB::table('users')->orderBy('id')->get(['id', 'email', 'password'])->keyBy('id');
        $outbox = DB::table('legacy_outbox')->count();
        $audits = DB::table('beta_audits')->count();

        [$code, $out] = $this->apply();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('試算（沒有寫入）：名單 3 行；會改密碼 1、email 1（共 2）', $out);
        $this->assertStringContainsString('略過・匯出之後新版又變了：1', $out);
        $this->assertEquals($before, DB::table('users')->orderBy('id')->get(['id', 'email', 'password'])->keyBy('id'), '試算不寫');
        foreach (['LegacyNew', 'legacy103@', '$2y$'] as $s) {
            $this->assertStringNotContainsString($s, $out);
        }

        $this->freshBackup();
        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 2]);
        $this->assertSame(0, $code, $out);
        $this->assertTrue(Hash::check('LegacyNew-102', DB::table('users')->where('id', $u[1000102]->id)->value('password')), '舊站新密碼登得進去');
        $this->assertSame('legacy103@example.org', DB::table('users')->where('id', $u[1000103]->id)->value('email'));
        $this->assertTrue(Hash::check('BetaAfterExport-104', DB::table('users')->where('id', $u[1000104]->id)->value('password')), '匯出後新版的改動不蓋');
        $this->assertSame('m1000105@example.org', DB::table('users')->where('id', $u[1000105]->id)->value('email'), '不在名單的不動');
        $this->assertSame((string) $before[$u[1000101]->id]->password, DB::table('users')->where('id', $u[1000101]->id)->value('password'));
        $this->assertSame($outbox, DB::table('legacy_outbox')->count(), '不排回寫');
        $this->assertSame($audits, DB::table('beta_audits')->count(), '直接寫表、不記 audit');

        // 覆蓋後再對帳：102、103 變成兩邊一樣
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$this->tmp}/h2.tsv"]));
        file_put_contents("{$this->tmp}/r2.tsv", $this->verify("{$this->tmp}/h2.tsv", false));
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--result' => "{$this->tmp}/r2.tsv"]));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/密碼：兩邊一樣：4\n/u', $out, '101、102、103、105（104 是測試直接改表、沒有紀錄）');
        $this->assertMatchesRegularExpression('/email：兩邊一樣：4\n/u', $out, '103 覆蓋後一樣；105 被占用不動');
    }

    public function test_apply_refuses_without_fresh_backup_or_matching_expect(): void
    {
        $u = $this->scenario();
        $this->prepare();
        $pw = DB::table('users')->where('id', $u[1000102]->id)->value('password');

        $this->freshBackup();
        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 2]); // 這裡 104 沒變，會改 3
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--expect 要等於這次「會改」的筆數 3', $out);
        [$code, $out] = $this->apply(['--apply' => true]);
        $this->assertSame(1, $code, '沒給 --expect');
        array_map('unlink', glob("{$this->tmp}/backup/*"));

        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 3]);
        $this->assertSame(1, $code, '沒有備份');
        $this->assertStringContainsString('找不到夠新的備份', $out);

        $db = config('database.connections.' . config('database.default') . '.database');
        $old = "{$this->tmp}/backup/{$db}-20261231-090000.sql.gz";
        file_put_contents($old, 'x');
        touch($old, time() - 3 * 3600);
        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 3]);
        $this->assertSame(1, $code, '備份太舊');
        $this->assertSame($pw, DB::table('users')->where('id', $u[1000102]->id)->value('password'), '都沒寫');
    }
}
