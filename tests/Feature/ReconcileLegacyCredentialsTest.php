<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// 切換前對帳（只讀）：公測期間在舊站改過密碼、email 的會員（Asana 1221265817500786；小布 12/23、12/24 審查）
// 舊站 basic 在測試庫裡另建一份；tools/legacy_verify_credentials.php 用臨時 cnf 連同一個測試庫（--db），跟 vm10 上一樣走 PDO
class ReconcileLegacyCredentialsTest extends TestCase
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
        $this->tmp = sys_get_temp_dir() . '/reconcile-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0700);
        file_put_contents("{$this->tmp}/cnf", sprintf("[client]\nuser=\"%s\"\npassword=\"%s\"\nhost=%s\nport=%s\n", $base['username'], $base['password'], $base['host'], $base['port']));
    }

    protected function tearDown(): void
    {
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        array_map('unlink', glob("{$this->tmp}/*"));
        rmdir($this->tmp);
        parent::tearDown();
    }

    // 搬過來時兩邊一樣：新版雜湊＝舊站明文（舊站匯出用 PHP 預設強度 10）
    private function member(int $lid, string $plain = 'OldPass-1', ?string $email = null): User
    {
        $email ??= "m{$lid}@example.org";
        $u = User::factory()->create(['legacy_id' => $lid, 'email' => $email]);
        DB::table('users')->where('id', $u->id)->update(['password' => password_hash($plain, PASSWORD_BCRYPT, ['cost' => 10])]);
        DB::connection('legacy')->table('basic')->insert(['id' => $lid, 'email' => $email, 'password' => $plain, 'nickname' => '舊名', 'status' => 2]);

        return $u->fresh();
    }

    // 測試跑在 CLI，沒登入的寫入 actor 會記成 console；網頁上是 guest。模擬網頁請求時把它關掉
    private function asWebRequest(bool $on): void
    {
        $p = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $p->setValue($this->app, ! $on);
        // 不在 console 時 CSRF 不會自動略過；這裡測的不是 CSRF
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
    }

    private function legacy(int $lid, array $set): void
    {
        DB::connection('legacy')->table('basic')->where('id', $lid)->update($set);
    }

    // 模擬 password_changed_at 上線（12/24 0.50.6）前的重設：欄位沒值、紀錄裡也沒有這個欄名
    private function beforeChangedAtColumn(User $u): void
    {
        DB::table('users')->where('id', $u->id)->update(['password_changed_at' => null]);
        foreach (DB::table('beta_audits')->where('table_name', 'users')->where('record_id', (string) $u->id)->get(['id', 'after']) as $r) {
            $after = json_decode((string) $r->after, true) ?: [];
            unset($after['password_changed_at']);
            DB::table('beta_audits')->where('id', $r->id)->update(['after' => json_encode($after)]);
        }
    }

    // 照 tools/reconcile-credentials.sh 三段跑；回傳 [第 3 段輸出, 第 2 段結果檔內容]
    private function reconcile(bool $ids = true): array
    {
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$this->tmp}/hashes.tsv"]));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->tmp}/hashes.tsv")), -4), '匯出檔要 600');
        $p = new Process(['php', base_path('tools/legacy_verify_credentials.php'), "--cnf={$this->tmp}/cnf", '--db=' . config('database.connections.legacy.database'), "--in={$this->tmp}/hashes.tsv"]);
        $p->mustRun();
        $this->assertSame('', $p->getErrorOutput());
        file_put_contents("{$this->tmp}/result.tsv", $p->getOutput());
        unlink("{$this->tmp}/hashes.tsv");
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--result' => "{$this->tmp}/result.tsv"] + ($ids ? ['--ids' => true] : [])));

        return [Artisan::output(), $p->getOutput()];
    }

    public function test_counts_each_case_and_marks_legacy_side_changes(): void
    {
        foreach (range(1000001, 1000011) as $lid) {
            $u[$lid] = $this->member($lid);
        }
        DB::table('users')->where('id', $u[1000011]->id)->update(['email_verified_at' => null]);
        DB::table('beta_audits')->delete(); // 建資料時記的不算
        $this->travel(5)->seconds(); // 同一秒內 updated_at 不會變

        // 1000001 兩邊一樣
        $this->legacy(1000002, ['password' => 'NewOnLegacy-2']);                         // 舊站改密碼
        $this->actingAs($u[1000003]);                                                   // 新版會員中心改密碼
        $u[1000003]->forceFill(['password' => Hash::make('NewOnBeta-3')])->save();
        $this->legacy(1000004, ['email' => 'changed4@example.org']);                     // 舊站改 email
        $this->actingAs($u[1000005]);                                                   // 新版本人改 email
        $u[1000005]->forceFill(['email' => 'beta5@example.org'])->save();
        auth()->logout();
        $this->legacy(1000006, ['email' => 'm1000001@example.org']);                     // 舊站改成新版別人的 email
        $this->legacy(1000007, ['email' => ' M1000007@Example.org ']);                   // 大小寫、空白不同不算
        DB::table('users')->where('id', $u[1000008]->id)->update(['deleted_at' => now()]); // 新版註銷：不算
        DB::connection('legacy')->table('basic')->where('id', 1000009)->delete();        // 舊站已經沒有
        $this->legacy(1000010, ['email' => '']);                                        // 舊站 email 空
        DB::table('users')->where('id', $u[1000010]->id)->update(['password' => 'not-a-bcrypt-hash']); // 新版雜湊壞掉

        [$out] = $this->reconcile();
        $this->assertStringContainsString('對帳（只讀）：10 位', $out);
        $this->assertMatchesRegularExpression('/舊站已經沒有這個編號：1\n    1000009\n/u', $out);
        $this->assertMatchesRegularExpression('/密碼：兩邊一樣：6\n/u', $out);
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：1\n/u', $out);
        $this->assertMatchesRegularExpression('/新版沒改過＝舊站改過：1\n    1000002\n/u', $out);
        $this->assertMatchesRegularExpression('/新版雜湊格式不對：1\n    1000010\n/u', $out);
        $this->assertMatchesRegularExpression('/email：兩邊一樣：5\n/u', $out);
        $this->assertMatchesRegularExpression('/email：新版本人改過：1\n/u', $out);
        $this->assertMatchesRegularExpression('/舊站是空的（不能照空值蓋）：1\n    1000010\n/u', $out);
        $this->assertMatchesRegularExpression('/舊站改過、新版沒跟上：1\n    1000004\n/u', $out);
        $this->assertMatchesRegularExpression('/新版別的帳號（不能直接蓋）：1\n    1000006\n/u', $out);
        $this->assertStringNotContainsString('1000008', $out, '註銷的不算');
        $this->assertStringNotContainsString('1000001', $out, '--ids 只印要處理的類別，不印兩邊一樣的');
    }

    // 小布 12/24 第 1 項：強度 10 的雜湊經帳密登入，框架重算雜湊（guest、只有 updated_at），之後舊站改密碼 → 還是要落 🔴
    public function test_login_rehash_is_not_counted_as_beta_password_change(): void
    {
        $u = $this->member(1000021, 'LoginPass-21');
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        $this->post('/login', ['email' => $u->email, 'password' => 'LoginPass-21'])->assertRedirect();
        $this->asWebRequest(false);
        $this->assertAuthenticatedAs($u);
        $this->assertFalse(str_starts_with((string) DB::table('users')->where('id', $u->id)->value('password'), '$2y$10$'), '登入後雜湊被重算（前提）');
        $this->assertTrue(DB::table('beta_audits')->where('record_id', (string) $u->id)->where('actor', 'guest')->exists(), '重算留 guest 紀錄（前提）');
        auth()->logout();
        $this->legacy(1000021, ['password' => 'ChangedOnLegacy-21']);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/新版只有登入重算雜湊＝舊站改過：1\n    1000021\n/u', $out);
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：0\n/u', $out);
    }

    // 忘記密碼重設：原本已驗證的 → 新版改過；原本沒驗證的會順便驗證 email，跟點驗證信分不出 → ⚠️（小布 12/24 第二輪第 1 項）
    public function test_password_reset_counts_as_beta_change_or_manual_when_it_also_verifies(): void
    {
        $a = $this->member(1000031);
        $b = $this->member(1000032);
        DB::table('users')->whereIn('id', [$a->id, $b->id])->update(['beta_invited_at' => now()->subDay()]);
        DB::table('users')->where('id', $b->id)->update(['email_verified_at' => null]);
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        foreach ([$a, $b] as $u) {
            $this->post('/reset-password', ['token' => Password::createToken($u->fresh()), 'email' => $u->email, 'password' => 'BrandNewPass-3x', 'password_confirmation' => 'BrandNewPass-3x'])
                ->assertRedirect(route('login'));
        }
        $this->asWebRequest(false);
        $this->assertNotNull(DB::table('users')->where('id', $b->id)->value('email_verified_at'), '重設時順便驗證 email（前提）');
        $this->beforeChangedAtColumn($a);
        $this->beforeChangedAtColumn($b);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：1\n/u', $out);
        $this->assertMatchesRegularExpression('/分不出是忘記密碼還是點驗證信（待人工）：1\n    1000032\n/u', $out);
        $this->assertMatchesRegularExpression('/＝舊站改過：0\n/u', $out);
    }

    // 小布 12/24 第三輪需修：已邀請的人忘記密碼重設、30 秒後登入、舊站再改密碼 → 不可以是 🔴（重設後登入不是登入重算）
    public function test_reset_then_login_later_is_not_counted_as_rehash(): void
    {
        $u = $this->member(1000081);
        DB::table('users')->where('id', $u->id)->update(['beta_invited_at' => now()->subDay()]);
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        $this->post('/reset-password', ['token' => Password::createToken($u->fresh()), 'email' => $u->email, 'password' => 'ResetOnBeta-81', 'password_confirmation' => 'ResetOnBeta-81'])
            ->assertRedirect(route('login'));
        $this->travel(30)->seconds();
        $this->post('/login', ['email' => $u->email, 'password' => 'ResetOnBeta-81'])->assertRedirect();
        $this->asWebRequest(false);
        $this->assertAuthenticatedAs($u);
        auth()->logout();
        $this->beforeChangedAtColumn($u);
        $keys = DB::table('beta_audits')->where('record_id', (string) $u->id)->orderBy('id')->get(['actor', 'after'])
            ->map(fn ($r) => $r->actor . ':' . implode(',', array_keys(json_decode($r->after, true))))->all();
        $this->assertSame(['guest:updated_at', "user:{$u->id}:last_login_at"], array_map(fn ($k) => str_replace(',updated_at', '', $k), $keys), '重設＋之後登入兩筆、跟登入重算同一個形狀（前提）');
        $this->legacy(1000081, ['password' => 'ChangedOnLegacy-81']);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：1\n/u', $out);
        $this->assertMatchesRegularExpression('/＝舊站改過：0\n/u', $out);
        $this->assertStringNotContainsString('1000081', $out);
    }

    // password_changed_at 上線後的重設：欄位有值 → 新版改過（不看紀錄）
    public function test_password_changed_at_value_counts_as_beta_change(): void
    {
        $u = $this->member(1000082);
        DB::table('users')->where('id', $u->id)->update(['email_verified_at' => null]); // 沒有這欄的話會落 ⚠️ 驗證信類
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        $this->post('/reset-password', ['token' => Password::createToken($u->fresh()), 'email' => $u->email, 'password' => 'ResetOnBeta-82', 'password_confirmation' => 'ResetOnBeta-82'])
            ->assertRedirect(route('login'));
        $this->asWebRequest(false);
        $this->assertNotNull(DB::table('users')->where('id', $u->id)->value('password_changed_at'), '前提');
        $this->legacy(1000082, ['password' => 'ChangedOnLegacy-82']);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：1\n/u', $out);
        $this->assertStringContainsString('分不出是忘記密碼還是點驗證信（待人工）：0', $out);
    }

    // 小布 12/24 第三輪建議 8：強度 10 卻有本人或 guest 只換密碼的紀錄 → 前提檢查不是 0（只數不印）
    public function test_premise_check_counts_cost10_with_password_only_records(): void
    {
        $a = $this->member(1000091);
        $b = $this->member(1000092);
        DB::table('beta_audits')->delete();
        [$out] = $this->reconcile();
        $this->assertStringContainsString('強度 10 卻有只換密碼紀錄：0（應為 0，OK）', $out);

        foreach ([[$a, "user:{$a->id}"], [$b, 'guest']] as [$u, $actor]) {
            DB::table('beta_audits')->insert(['actor' => $actor, 'table_name' => 'users', 'record_id' => (string) $u->id, 'action' => 'updated',
                'before' => '{}', 'after' => json_encode(['updated_at' => now()->toDateTimeString()]), 'created_at' => now()]);
        }
        [$out] = $this->reconcile();
        $this->assertStringContainsString('強度 10 卻有只換密碼紀錄：2（🔴', $out);
        $this->assertStringNotContainsString('1000091', $out, '只數不印');
    }

    // 強度先判、特殊紀錄（小布 12/24 第二輪第 1～3 項）
    public function test_hash_cost_first_then_special_records(): void
    {
        foreach ([1000071, 1000072, 1000073, 1000074] as $lid) {
            $u[$lid] = $this->member($lid);
            $this->legacy($lid, ['password' => "ChangedOnLegacy-{$lid}"]);
        }
        DB::table('users')->whereIn('id', [$u[1000071]->id, $u[1000072]->id])->update(['email_verified_at' => null]);
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        // 1000071：沒驗證的人點驗證信（guest，帶 email_verified_at），雜湊還是強度 10 → 🔴，不看紀錄
        $link = fn (User $x) => URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $x->id, 'hash' => sha1($x->email)]);
        $this->get($link($u[1000071]))->assertRedirect();
        // 1000072：先登入（重算成新強度）、登出，再點驗證信 → ⚠️ 分不出忘記密碼還是驗證信
        $this->post('/login', ['email' => $u[1000072]->email, 'password' => 'OldPass-1'])->assertRedirect();
        auth()->logout();
        $this->travel(5)->seconds();
        $this->get($link($u[1000072]))->assertRedirect();
        $this->asWebRequest(false);
        // 1000073：新強度、查不到任何原因 → ⚠️
        DB::table('users')->where('id', $u[1000073]->id)->update(['password' => Hash::make('Whatever-73')]);
        // 1000074：紀錄裡帶 password_changed_at（欄位回滾後的舊紀錄）→ 新版改過
        DB::table('users')->where('id', $u[1000074]->id)->update(['password' => Hash::make('Whatever-74')]);
        DB::table('beta_audits')->insert(['actor' => "user:{$u[1000074]->id}", 'table_name' => 'users', 'record_id' => (string) $u[1000074]->id, 'action' => 'updated',
            'before' => '{}', 'after' => json_encode(['password_changed_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]), 'created_at' => now()]);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/新版沒改過＝舊站改過：1\n    1000071\n/u', $out);
        $this->assertMatchesRegularExpression('/分不出是忘記密碼還是點驗證信（待人工）：1\n    1000072\n/u', $out);
        $this->assertMatchesRegularExpression('/已是新強度但查不到原因（待人工）：1\n    1000073\n/u', $out);
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：1\n/u', $out);
    }

    // 名單外的人帳密對也會重算雜湊、接著被登出（沒有登入紀錄），跟忘記密碼重設分不出來 → ⚠️ 待人工，不能當成新版改過而漏掉
    public function test_uninvited_rehash_without_login_is_ambiguous(): void
    {
        config(['loveuno.beta_invite_only' => true]);
        $u = $this->member(1000061, 'Uninvited-61');
        DB::table('users')->where('id', $u->id)->update(['beta_invited_at' => null]);
        DB::table('beta_audits')->delete();
        $this->travel(5)->seconds();
        $this->asWebRequest(true);
        $this->post('/login', ['email' => $u->email, 'password' => 'Uninvited-61']);
        $this->asWebRequest(false);
        $this->assertGuest();
        $this->assertFalse(str_starts_with((string) DB::table('users')->where('id', $u->id)->value('password'), '$2y$10$'), '名單外也重算了（前提）');
        $this->legacy(1000061, ['password' => 'ChangedOnLegacy-61']);

        [$out] = $this->reconcile();
        $this->assertMatchesRegularExpression('/分不出是重設還是名單外登入重算（待人工）：1\n    1000061\n/u', $out);
        $this->assertMatchesRegularExpression('/新版本人改過（會員中心或忘記密碼）：0\n/u', $out);
    }

    public function test_read_only_and_never_prints_passwords_or_emails(): void
    {
        $this->member(1000041);
        $this->member(1000042);
        $this->legacy(1000042, ['password' => 'Secret-On-Legacy', 'email' => 'secret42@example.org']);
        $snap = fn () => [
            DB::table('users')->orderBy('id')->get(['id', 'email', 'password', 'updated_at'])->toJson(),
            DB::connection('legacy')->table('basic')->orderBy('id')->get()->toJson(),
            DB::table('beta_audits')->count(),
            DB::table('legacy_outbox')->count(),
        ];
        $before = $snap();

        [$out, $result] = $this->reconcile();

        foreach (['OldPass-1', 'Secret-On-Legacy', 'secret42@', 'm1000041@', 'm1000042@', '$2y$'] as $s) {
            $this->assertStringNotContainsString($s, $out);
            $this->assertStringNotContainsString($s, $result, '舊站那端帶回來的只有編號與代碼');
        }
        $this->assertMatchesRegularExpression('/^(\d+\t(same|diff|legacy_empty|bad_hash|legacy_missing)\t(same|diff|legacy_empty|-)\t([0-9a-f]{64}|-)\n)+$/', $result);
        $this->assertSame($before, $snap(), '新版、舊站、audit、outbox 都不能動');
    }

    // 小布 12/24 第二輪建議 6：--db 不合規要報錯，不能安靜退回正式庫名
    public function test_verify_script_rejects_bad_db_name(): void
    {
        file_put_contents("{$this->tmp}/in.tsv", "1000001\tx\ty\n");
        $p = new Process(['php', base_path('tools/legacy_verify_credentials.php'), "--cnf={$this->tmp}/cnf", '--db=bad;name', "--in={$this->tmp}/in.tsv"]);
        $p->run();
        $this->assertSame(2, $p->getExitCode());
        $this->assertSame('', $p->getOutput());
    }

    public function test_without_ids_prints_counts_only_and_limit_works(): void
    {
        $this->member(1000051);
        $this->member(1000052);
        $this->legacy(1000052, ['password' => 'x']);

        [$out] = $this->reconcile(false);
        $this->assertMatchesRegularExpression('/新版沒改過＝舊站改過：1\n/u', $out);
        $this->assertStringNotContainsString('1000052', $out);

        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$this->tmp}/one.tsv", '--limit' => 1]));
        $this->assertCount(1, file("{$this->tmp}/one.tsv"));
        $this->assertSame(1, Artisan::call('legacy:reconcile-credentials', ['--export' => "{$this->tmp}/one.tsv"]), '已有內容的匯出檔不覆蓋');
    }
}
