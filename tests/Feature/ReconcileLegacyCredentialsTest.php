<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// 切換前對帳（只讀）：公測期間在舊站改過密碼、email 的會員（Asana 1221265817500786；小布 12/23 審切換手冊 §五-5）
// 舊站 basic 在測試庫裡另建一份（跟 PushLegacyOutboxTest 一樣），legacy 連線指到同一個測試庫
class ReconcileLegacyCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true]);
        $base = config('database.connections.' . config('database.default'));
        config(['database.connections.legacy' => array_merge($base, ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci', 'strict' => false])]);
        DB::purge('legacy');
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        DB::connection('legacy')->statement('CREATE TABLE basic (id INT PRIMARY KEY, email VARCHAR(50), password VARCHAR(50), nickname VARCHAR(20), status INT, modify_date TIMESTAMP NULL) CHARSET utf8mb3');
    }

    protected function tearDown(): void
    {
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `basic`');
        parent::tearDown();
    }

    // 搬過來時兩邊一樣：新版雜湊＝舊站明文
    private function member(int $lid, string $plain = 'OldPass-1', ?string $email = null): User
    {
        $email ??= "m{$lid}@example.org";
        $u = User::factory()->create(['legacy_id' => $lid, 'email' => $email]);
        DB::table('users')->where('id', $u->id)->update(['password' => Hash::make($plain)]);
        DB::connection('legacy')->table('basic')->insert(['id' => $lid, 'email' => $email, 'password' => $plain, 'nickname' => '舊名', 'status' => 2]);

        return $u->fresh();
    }

    private function run_(array $opts = []): string
    {
        $this->assertSame(0, Artisan::call('legacy:reconcile-credentials', $opts));

        return Artisan::output();
    }

    public function test_counts_each_case_and_marks_legacy_side_changes(): void
    {
        foreach (range(1000001, 1000009) as $lid) {
            $u[$lid] = $this->member($lid);
        }
        DB::table('beta_audits')->delete(); // 建資料時記的不算
        $this->travel(5)->seconds(); // 同一秒內 updated_at 不會變，只改密碼就連 updated_at 的紀錄都沒有
        // 1000001 兩邊一樣
        DB::connection('legacy')->table('basic')->where('id', 1000002)->update(['password' => 'NewOnLegacy-2']);   // 舊站改密碼
        $this->actingAs($u[1000003]);                                                                               // 新版本人改密碼
        $u[1000003]->forceFill(['password' => Hash::make('NewOnBeta-3')])->save();
        DB::connection('legacy')->table('basic')->where('id', 1000004)->update(['email' => 'changed4@example.org']); // 舊站改 email
        $this->actingAs($u[1000005]);                                                                               // 新版本人改 email
        $u[1000005]->forceFill(['email' => 'beta5@example.org'])->save();
        auth()->logout();
        DB::connection('legacy')->table('basic')->where('id', 1000006)->update(['email' => 'm1000001@example.org']); // 舊站改成新版別人的 email
        DB::connection('legacy')->table('basic')->where('id', 1000007)->update(['email' => ' M1000007@Example.org ']); // 大小寫、空白不同不算
        DB::table('users')->where('id', $u[1000008]->id)->update(['deleted_at' => now()]);                          // 新版註銷：不算
        DB::connection('legacy')->table('basic')->where('id', 1000009)->delete();                                   // 舊站已經沒有

        $out = $this->run_(['--ids' => true]);
        $this->assertStringContainsString('新版舊站會員 8 位', $out);
        $this->assertMatchesRegularExpression('/舊站已經沒有這個編號：1\n    1000009\n/u', $out);
        $this->assertMatchesRegularExpression('/密碼：兩邊一樣：5\n/u', $out);
        $this->assertMatchesRegularExpression('/新版可能改過（有只改 updated_at 的紀錄）：1\n    1000003\n/u', $out);
        $this->assertMatchesRegularExpression('/舊站改過（要處理）：1\n    1000002\n/u', $out);
        $this->assertMatchesRegularExpression('/email：兩邊一樣：4\n/u', $out);
        $this->assertMatchesRegularExpression('/email：新版本人改過：1\n    1000005\n/u', $out);
        $this->assertMatchesRegularExpression('/email：舊站改過、新版沒跟上（要處理）：1\n    1000004\n/u', $out);
        $this->assertMatchesRegularExpression('/新版別的帳號（不能直接蓋）：1\n    1000006\n/u', $out);
        $this->assertStringNotContainsString('1000008', $out, '註銷的不算');
    }

    public function test_read_only_and_never_prints_passwords_or_emails(): void
    {
        $this->member(1000011);
        $this->member(1000012);
        DB::connection('legacy')->table('basic')->where('id', 1000012)->update(['password' => 'Secret-On-Legacy', 'email' => 'secret12@example.org']);
        $before = [
            DB::table('users')->orderBy('id')->get(['id', 'email', 'password', 'updated_at'])->toJson(),
            DB::connection('legacy')->table('basic')->orderBy('id')->get()->toJson(),
            DB::table('beta_audits')->count(),
            DB::table('legacy_outbox')->count(),
        ];

        $out = $this->run_(['--ids' => true]);

        foreach (['OldPass-1', 'Secret-On-Legacy', 'secret12@', 'm1000011@', 'm1000012@', '$2y$'] as $s) {
            $this->assertStringNotContainsString($s, $out);
        }
        $this->assertSame($before, [
            DB::table('users')->orderBy('id')->get(['id', 'email', 'password', 'updated_at'])->toJson(),
            DB::connection('legacy')->table('basic')->orderBy('id')->get()->toJson(),
            DB::table('beta_audits')->count(),
            DB::table('legacy_outbox')->count(),
        ], '新版、舊站、audit、outbox 都不能動');
    }

    public function test_without_ids_prints_counts_only_and_limit_works(): void
    {
        $this->member(1000021);
        $this->member(1000022);
        DB::connection('legacy')->table('basic')->where('id', 1000022)->update(['password' => 'x']);

        $out = $this->run_();
        $this->assertMatchesRegularExpression('/舊站改過（要處理）：1\n/u', $out);
        $this->assertStringNotContainsString('1000022', $out);

        $out = $this->run_(['--limit' => 1]);
        $this->assertStringContainsString('新版舊站會員 1 位（--limit=1）', $out);
    }
}
