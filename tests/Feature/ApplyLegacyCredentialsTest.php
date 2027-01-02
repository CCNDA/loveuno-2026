<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Q10 甲：legacy:apply-credentials（Asana 1221265817500786；小布 12/24 複審第 1 項、審 4bbec9d）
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
        @unlink("{$t}/hashes.tsv");
        @unlink("{$t}/only.tsv");
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$t}/hashes.tsv"]));
        file_put_contents("{$t}/result.tsv", $this->verify("{$t}/hashes.tsv", false));
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--result' => "{$t}/result.tsv", '--write-ids' => "{$t}/list.tsv"]));
        $this->assertFileDoesNotExist("{$t}/list.tsv.part");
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

    private function undoFiles(): array
    {
        return glob("{$this->tmp}/backup/credentials-undo-*.tsv") ?: [];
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
        // 103 舊信箱的退信標記、待換信箱、重設 token：換 email 時都要清（小布 12/24 apply 第 3 項）
        DB::table('users')->where('id', $u[1000103]->id)->update(['email_bounced_at' => now(), 'email_bounce_reason' => 'bounced', 'email_pending' => 'pending103@example.org', 'email_verified_at' => null]);
        DB::table('password_reset_tokens')->insert(['email' => 'm1000103@example.org', 'token' => 'x', 'created_at' => now()]);
        $this->prepare();
        $this->assertSame("1000102\tpassword\n1000104\tpassword\n1000103\temail\n", file_get_contents("{$this->tmp}/list.tsv"));
        DB::table('users')->where('id', $u[1000104]->id)->update(['password' => Hash::make('BetaAfterExport-104')]); // 匯出後新版又變了
        $before = DB::table('users')->orderBy('id')->get(['id', 'email', 'password', 'remember_token'])->keyBy('id');
        $outbox = DB::table('legacy_outbox')->count();
        $audits = DB::table('beta_audits')->count();

        [$code, $out] = $this->apply();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('試算（沒有寫入）：名單 3 行；會改密碼 1、email 1（共 2）', $out);
        $this->assertStringContainsString('略過・匯出之後新版又變了：1', $out);
        $this->assertEquals($before, DB::table('users')->orderBy('id')->get(['id', 'email', 'password', 'remember_token'])->keyBy('id'), '試算不寫');
        $this->assertSame([], $this->undoFiles());

        $this->freshBackup();
        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 2]);
        $this->assertSame(0, $code, $out);
        foreach (['LegacyNew', 'legacy103@', 'm1000103@', '$2y$'] as $s) {
            $this->assertStringNotContainsString($s, $out);
        }
        $this->assertTrue(Hash::check('LegacyNew-102', DB::table('users')->where('id', $u[1000102]->id)->value('password')), '舊站新密碼登得進去');
        $this->assertNotSame($before[$u[1000102]->id]->remember_token, DB::table('users')->where('id', $u[1000102]->id)->value('remember_token'), 'remember_token 有換');
        $m = DB::table('users')->where('id', $u[1000103]->id)->first();
        $this->assertSame('legacy103@example.org', $m->email);
        $this->assertNotNull($m->email_verified_at, '舊站 status 2 → 已驗證');
        $this->assertNull($m->email_bounced_at);
        $this->assertSame('', $m->email_bounce_reason);
        $this->assertNull($m->email_pending);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'm1000103@example.org')->count(), '舊信箱的重設 token 刪掉');
        $this->assertTrue(Hash::check('BetaAfterExport-104', DB::table('users')->where('id', $u[1000104]->id)->value('password')), '匯出後新版的改動不蓋');
        $this->assertSame('m1000105@example.org', DB::table('users')->where('id', $u[1000105]->id)->value('email'), '不在名單的不動');
        $this->assertSame((string) $before[$u[1000101]->id]->password, DB::table('users')->where('id', $u[1000101]->id)->value('password'));
        $this->assertSame($outbox, DB::table('legacy_outbox')->count(), '不排回寫');
        // audit 只記一筆標記、不放值
        $new = DB::table('beta_audits')->orderBy('id')->skip($audits)->take(10)->get(['actor', 'after', 'before']);
        $this->assertSame([['console', '{"credentials_from_legacy":"password"}', '{}'], ['console', '{"credentials_from_legacy":"email"}', '{}']],
            $new->map(fn ($r) => [$r->actor, $r->after, $r->before])->all());

        // 改前值檔：600、印了還原指令
        $undo = $this->undoFiles();
        $this->assertCount(1, $undo);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($undo[0])), -4));
        $this->assertStringContainsString("--restore={$undo[0]}", $out);

        // 同一份檔再跑一次：全部略過（匯出之後新版又變了），不會再寫
        [$code, $out] = $this->apply();
        $this->assertStringContainsString('會改密碼 0、email 0（共 0）', $out);
        $this->assertStringContainsString('略過・匯出之後新版又變了：3', $out);

        // 覆蓋後再對帳：102、103 變成兩邊一樣
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$this->tmp}/h2.tsv"]));
        file_put_contents("{$this->tmp}/r2.tsv", $this->verify("{$this->tmp}/h2.tsv", false));
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--result' => "{$this->tmp}/r2.tsv"]));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/密碼：兩邊一樣：4\n/u', $out, '101、102、103、105（104 是測試直接改表、沒有紀錄）');
        $this->assertMatchesRegularExpression('/email：兩邊一樣：4\n/u', $out, '103 覆蓋後一樣；105 被占用不動');

        // 還原：試算不動、--apply 改回原值（之後本人又改過的不動）
        DB::table('users')->where('id', $u[1000102]->id)->update(['password' => Hash::make('ChangedAfterApply-102')]);
        // 小雙 12/24 審 PR #48 小備註 1：換回舊信箱時，被覆蓋那個信箱（目前值）的重設 token 也要刪；別人的不動（陰性對照）
        DB::table('password_reset_tokens')->insert([
            ['email' => 'legacy103@example.org', 'token' => 'y', 'created_at' => now()],
            ['email' => 'm1000101@example.org', 'token' => 'z', 'created_at' => now()],
            // 小雙 12/26 複審：換回去的舊信箱若期間留下別人的重設 token，也一起刪
            ['email' => 'm1000103@example.org', 'token' => 'w', 'created_at' => now()],
        ]);
        $code = Artisan::call('legacy:apply-credentials', ['--restore' => $undo[0], '--backup-dir' => "{$this->tmp}/backup"]);
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('試算（沒有寫入）：還原 1 筆', $out);
        $this->assertStringContainsString('略過・寫入之後又變了（不動）：1', $out);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'legacy103@example.org')->count(), '還原試算不刪 token');
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'm1000103@example.org')->count(), '還原試算也不刪舊信箱的 token');
        $this->assertSame(0, Artisan::call('legacy:apply-credentials', ['--restore' => $undo[0], '--backup-dir' => "{$this->tmp}/backup", '--apply' => true, '--expect' => 1]));
        $m = DB::table('users')->where('id', $u[1000103]->id)->first();
        $this->assertSame('m1000103@example.org', $m->email);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'legacy103@example.org')->count(), '被覆蓋那個信箱的重設 token 刪掉');
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'm1000103@example.org')->count(), '換回去的舊信箱殘留 token 也刪掉');
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'm1000101@example.org')->count(), '別人的 token 不動');
        $this->assertSame('bounced', $m->email_bounce_reason);
        $this->assertSame('pending103@example.org', $m->email_pending);
        $this->assertNull($m->email_verified_at);
        $this->assertTrue(Hash::check('ChangedAfterApply-102', DB::table('users')->where('id', $u[1000102]->id)->value('password')), '寫入後又改過的不還原');
    }

    // 小布 12/24 小註 1：還原時舊 email 這段期間被別人註冊走 → 那位略過，其他照常還原，不要整批撞唯一鍵失敗
    public function test_restore_skips_email_when_old_address_was_taken(): void
    {
        $u = $this->scenario();
        $this->prepare();
        $this->freshBackup();
        $pw102 = DB::table('users')->where('id', $u[1000102]->id)->value('password');
        $this->assertSame(0, $this->apply(['--apply' => true, '--expect' => 3])[0]);
        $undo = $this->undoFiles()[0];
        User::factory()->create(['email' => 'm1000103@example.org']); // 103 的舊 email 被新註冊的人用了

        $restore = fn (array $o = []) => [Artisan::call('legacy:apply-credentials', ['--restore' => $undo, '--backup-dir' => "{$this->tmp}/backup", '--ids' => true] + $o), Artisan::output()];
        [$code, $out] = $restore();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('試算（沒有寫入）：還原 2 筆', $out);
        $this->assertStringContainsString('略過・舊 email 已被別人用（不動）：1：1000103', $out);
        [$code, $out] = $restore(['--apply' => true, '--expect' => 2]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($pw102, DB::table('users')->where('id', $u[1000102]->id)->value('password'), '其他人照常還原');
        $this->assertSame('legacy103@example.org', DB::table('users')->where('id', $u[1000103]->id)->value('email'), '撞到的那位不動');
    }

    // 小鹿 1/1：改前值檔的欄位要跟覆蓋時存的一模一樣，不對的那一列略過，其他照常還原
    public function test_restore_only_accepts_the_columns_saved_by_apply(): void
    {
        $u = $this->scenario();
        $this->prepare();
        $this->freshBackup();
        $pw102 = DB::table('users')->where('id', $u[1000102]->id)->value('password');
        $this->assertSame(0, $this->apply(['--apply' => true, '--expect' => 3])[0]);
        $undo = $this->undoFiles()[0];
        $good = file($undo, FILE_IGNORE_NEW_LINES);
        $restore = function (array $lines, array $o = []) use ($undo) {
            file_put_contents($undo, implode("\n", $lines) . "\n");

            return [Artisan::call('legacy:apply-credentials', ['--restore' => $undo, '--backup-dir' => "{$this->tmp}/backup", '--ids' => true] + $o), Artisan::output()];
        };
        $change = fn (callable $f) => array_map(function ($l) use ($f) {
            $c = explode("\t", $l);
            if ($c[0] === '1000103') {
                $c[3] = base64_encode(json_encode($f(json_decode(base64_decode($c[3]), true))));
            }

            return implode("\t", $c);
        }, $good);

        $this->assertStringContainsString('還原 3 筆', $restore($good)[1], '沒改過的檔三筆都收');
        $bad = [
            '多一欄' => fn ($b) => $b + ['name' => 'x'],
            '換一欄' => fn ($b) => array_diff_key($b, ['email_pending' => 1]) + ['name' => 'x'],
            '少一欄' => fn ($b) => array_diff_key($b, ['email_pending' => 1]),
            '值是陣列' => fn ($b) => ['email_pending' => ['x']] + $b,
            '信箱是空值' => fn ($b) => ['email' => null] + $b,
            '信箱是空字串' => fn ($b) => ['email' => ''] + $b,
            '不是陣列' => fn ($b) => 'x',
        ];
        foreach ($bad as $why => $f) {
            [$code, $out] = $restore($change($f));
            $this->assertSame(0, $code, $why);
            $this->assertStringContainsString('還原 2 筆', $out, $why);
            $this->assertStringContainsString('略過・檔案內容不對：1：1000103', $out, $why);
        }
        $name = DB::table('users')->where('id', $u[1000103]->id)->value('name');
        [$code, $out] = $restore($change($bad['多一欄']), ['--apply' => true, '--expect' => 2]);
        $this->assertSame(0, $code, $out);
        $m = DB::table('users')->where('id', $u[1000103]->id)->first();
        $this->assertSame([$name, 'legacy103@example.org'], [$m->name, $m->email], '不對的那一列整列不動');
        $this->assertSame($pw102, DB::table('users')->where('id', $u[1000102]->id)->value('password'), '其他人照常還原');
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
        $this->assertSame([], $this->undoFiles());
    }

    // 小布 12/24 apply 第 1 項：試算之後、寫入當下有人改 → UPDATE 的 WHERE 帶匯出時的值擋下，整批 rollback
    public function test_change_between_check_and_update_rolls_back_whole_batch(): void
    {
        $u = $this->scenario();
        $this->prepare();
        $this->freshBackup();
        $before = DB::table('users')->orderBy('id')->get(['id', 'email', 'password'])->keyBy('id');
        $target = $u[1000104]->id; // 名單上第 2 位；第 1 位（102）已經寫了，要一起退回
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$fired, $target) {
            if (! $fired && str_starts_with(strtolower($sql), 'update `users`') && in_array($target, $bindings, true)) {
                $fired = true;
                DB::table('users')->where('id', $target)->update(['password' => Hash::make('SneakyChange-104')]); // 鎖與重讀之後、UPDATE 之前
            }
        });

        [$code, $out] = $this->apply(['--apply' => true, '--expect' => 3]);
        $this->assertTrue($fired, '前提：真的在 UPDATE 前改了');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('舊站編號 1000104 寫入時影響列數不是 1，整批沒有寫入', $out);
        $this->assertSame((string) $before[$u[1000102]->id]->password, DB::table('users')->where('id', $u[1000102]->id)->value('password'), '第 1 位一起退回');
        $this->assertSame('m1000103@example.org', DB::table('users')->where('id', $u[1000103]->id)->value('email'));
        $this->assertSame([], $this->undoFiles(), '沒寫就不留改前值檔');
    }

    // 小布 12/24 apply 第 4 項：名單與覆蓋檔要同一輪、夠新
    public function test_refuses_mismatched_or_stale_inputs(): void
    {
        $this->scenario();
        $this->prepare();
        $list = "{$this->tmp}/list.tsv";
        $emit = "{$this->tmp}/emit.tsv";

        $orig = file_get_contents($list);
        file_put_contents($list, "1000102\tpassword\n1000103\temail\n");
        [$code, $out] = $this->apply();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('名單與覆蓋檔的編號不一樣', $out);
        file_put_contents($list, $orig);

        touch($emit, time() - 600);
        [$code, $out] = $this->apply();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('修改時間相差超過 5 分鐘', $out);

        touch($list, time() - 3 * 3600);
        touch($emit, time() - 3 * 3600);
        [$code, $out] = $this->apply();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('輸入檔是 180 分鐘前產的', $out);
    }

    // 略過的幾種：有 password_changed_at、舊站密碼空（-）、新 email 已被占用、兩位要改成同一個 email；舊站沒啟用 → email 未驗證
    public function test_skip_reasons_and_unverified_status(): void
    {
        foreach ([1000201, 1000202, 1000203, 1000204, 1000205, 1000206] as $lid) {
            $u[$lid] = $this->member($lid);
        }
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $L = fn (int $lid, array $set) => DB::connection('legacy')->table('basic')->where('id', $lid)->update($set);
        $L(1000201, ['password' => 'Legacy-201']);
        $L(1000202, ['password' => 'Legacy-202']);
        $L(1000203, ['email' => 'taken203@example.org']);
        $L(1000204, ['email' => 'same@example.org']);
        $L(1000205, ['email' => 'same@example.org']);
        $L(1000206, ['email' => 'new206@example.org', 'status' => 1]); // 舊站改 email 後要重新啟用
        $this->prepare();
        // 試算之後才發生的：201 在新版重設過（password_changed_at）、203 的新 email 被別人拿去用
        DB::table('users')->where('id', $u[1000201]->id)->update(['password_changed_at' => now()]);
        User::factory()->create(['email' => 'taken203@example.org']);
        // 202：舊站明文空的（覆蓋檔寫 -）
        $emit = "{$this->tmp}/emit.tsv";
        $t = filemtime($emit);
        file_put_contents($emit, preg_replace('/^(1000202\t[^\t]*\t[^\t]*\t)[^\t]*/m', '$1-', file_get_contents($emit)));
        touch($emit, $t);

        [$code, $out] = $this->apply(['--ids' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('會改密碼 0、email 1（共 1）', $out);
        $this->assertStringContainsString('略過・新版本人換過密碼：1：1000201', $out);
        $this->assertStringContainsString('略過・舊站密碼空的或雜湊不對：1：1000202', $out);
        $this->assertStringContainsString('略過・舊站 email 已被別的帳號用了：1：1000203', $out);
        $this->assertStringContainsString('略過・名單裡兩位要改成同一個 email：2：1000204, 1000205', $out);

        $this->freshBackup();
        $this->assertSame(0, $this->apply(['--apply' => true, '--expect' => 1])[0]);
        $m = DB::table('users')->where('id', $u[1000206]->id)->first();
        $this->assertSame('new206@example.org', $m->email);
        $this->assertNull($m->email_verified_at, '舊站 status 1（沒啟用）→ 未驗證');
    }

    // 小雙 12/24 審 PR #48 小備註 2：「兩位要改成同一個 email」大小寫不同也算同一個（覆蓋檔已小寫，防萬一）
    public function test_same_email_check_ignores_case(): void
    {
        foreach ([1000301, 1000302, 1000303] as $lid) {
            $u[$lid] = $this->member($lid);
        }
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $L = fn (int $lid, array $set) => DB::connection('legacy')->table('basic')->where('id', $lid)->update($set);
        $L(1000301, ['email' => 'dup@example.org']);
        $L(1000302, ['email' => 'dup2@example.org']);
        $L(1000303, ['email' => 'solo@example.org']);
        $this->prepare();
        // 覆蓋檔裡 302 的 email 改成跟 301 只差大小寫（不保證上游永遠小寫）
        $emit = "{$this->tmp}/emit.tsv";
        $t = filemtime($emit);
        file_put_contents($emit, preg_replace('/^(1000302(?:\t[^\t]*){3}\t)dup2@example\.org/m', '$1DUP@Example.org', file_get_contents($emit), -1, $n));
        $this->assertSame(1, $n);
        touch($emit, $t);

        [$code, $out] = $this->apply(['--ids' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('略過・名單裡兩位要改成同一個 email：2：1000301, 1000302', $out);
        $this->assertStringContainsString('會改密碼 0、email 1（共 1）', $out, '陰性對照：303 不受影響');
    }
}
