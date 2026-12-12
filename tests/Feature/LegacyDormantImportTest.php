<?php

namespace Tests\Feature;

use App\Http\Middleware\LogoutSuspended;
use App\Models\AdminAction;
use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 舊站「兩年沒登入關閉」（status = -1、complete1 = -1，h2019/check_mail_queue.php）不是封鎖：
// 匯入後不當停權、可以登入（熊叔叔 2026-12-07 TG 甲）；管理員封鎖（status * -1）、停用（-11～-16）照舊停。
// 舊站 login_date（台北時間）帶進 users.last_login_at。
class LegacyDormantImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-dormant-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    // 舊站一位會員；$over 蓋掉預設值，值是 null 的鍵拿掉（模擬舊版匯出檔沒有那一欄）
    private function row(int $id, array $over = []): array
    {
        $row = array_merge([
            'legacy_id' => $id, 'status' => 2, 'complete1' => 1, 'check_status' => 0, 'login_date' => '0000-00-00 00:00:00',
            'email' => "d{$id}@example.com", 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
            'nickname' => "會員{$id}", 'gender' => '女', 'birth_year' => 1990, 'live_place' => '', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => null, 'photo' => null,
        ], $over);

        // 久未登入關閉的：舊站一定有寄出的兩年通知（mail_queue mclass=3、send=1）；要測沒有紀錄的就明寫 null
        if ($row['status'] === -1 && ($row['complete1'] ?? null) === -1 && ! array_key_exists('dormant_mailed_at', $over)) {
            $row += ['dormant_queued_at' => '2026-01-01 04:30:00', 'dormant_mailed_at' => '2026-01-01 05:30:00'];
        }

        return array_filter($row, fn ($v) => $v !== null);
    }

    private function write(array $rows): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => $rows], JSON_UNESCAPED_UNICODE));
    }

    private function u(int $id): User
    {
        return User::withoutGlobalScopes()->where('legacy_id', $id)->firstOrFail();
    }

    private function login(int $id): \Illuminate\Testing\TestResponse
    {
        return $this->post('/login', ['email' => "d{$id}@example.com", 'password' => 'old-pass']);
    }

    // 每一種舊站狀態各一位
    public function test_each_legacy_status_maps_to_the_right_kind(): void
    {
        $this->write([
            $this->row(1000201, ['status' => 2]),                                          // 交友會員
            $this->row(1000202, ['status' => -1, 'complete1' => -1, 'check_status' => 3]), // 兩年沒登入關閉（排程寫的）
            $this->row(1000203, ['status' => -1, 'complete1' => -1, 'check_status' => 0]), // 同上，半年後 check_status 被歸 0
            $this->row(1000204, ['status' => -2, 'complete1' => 1]),                        // 管理員封鎖交友會員（2 * -1）
            $this->row(1000205, ['status' => -1, 'complete1' => 0]),                        // 管理員封鎖未啟用的（1 * -1）：complete1 不是 -1
            $this->row(1000206, ['status' => -12, 'complete1' => 1, 'suspend_reason' => '冒用']), // 停用（帳號有問題）
            $this->row(1000207, ['status' => -1, 'complete1' => null]),                    // 舊版匯出檔沒有 complete1：分不出來，照舊停權
            $this->row(1000208, ['status' => 1, 'complete1' => 0]),                         // 未啟用
            $this->row(1000209, ['status' => -4, 'complete1' => 1]),                        // 管理員封鎖社群會員
        ]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();

        // 兩年沒登入關閉：不是停權、email 已驗證、記 legacy_dormant、legacy_status 原值留著
        foreach ([1000202, 1000203] as $id) {
            $u = $this->u($id);
            $this->assertNull($u->suspended_at, "{$id} 不該停權");
            $this->assertTrue((bool) $u->is_active, "{$id} 要是啟用");
            $this->assertNotNull($u->email_verified_at, "{$id} email 已驗證");
            $this->assertTrue($u->legacy_dormant, "{$id} 要記 legacy_dormant");
            $this->assertSame(-1, $u->legacy_status);
            $this->assertFalse($u->legacyBlocked());
        }
        $this->assertNull($this->u(1000201)->suspended_at);
        $this->assertFalse($this->u(1000201)->legacy_dormant);

        // 真的封鎖／停用：照舊停
        foreach ([1000204 => 'ban', 1000205 => 'ban', 1000206 => 'hold', 1000207 => 'ban', 1000209 => 'ban'] as $id => $kind) {
            $u = $this->u($id);
            $this->assertNotNull($u->suspended_at, "{$id} 要停權");
            $this->assertFalse((bool) $u->is_active);
            $this->assertSame($kind, $u->suspend_kind, "{$id} 的種類");
            $this->assertFalse($u->legacy_dormant);
            $this->assertTrue($u->legacyBlocked());
        }
        $this->assertNull($this->u(1000208)->email_verified_at); // 未啟用：要重新驗證
        $this->assertNull($this->u(1000208)->suspended_at);

        // 登入：兩年沒登入關閉的進得來；封鎖的看到停權
        $this->login(1000202)->assertRedirect();
        $this->assertAuthenticated();
        $this->assertNotNull($this->u(1000202)->last_login_at);
        $this->post('/logout');
        $this->login(1000204)->assertSessionHasErrors(['email' => LogoutSuspended::MESSAGE]);
        $this->assertGuest();
        $this->login(1000205)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    // 舊站 login_date 是台北時間 → last_login_at；0000-00-00 不寫
    public function test_login_date_becomes_last_login_at_in_taipei_time(): void
    {
        $this->write([
            $this->row(1000301, ['login_date' => '2024-05-01 08:30:00']),
            $this->row(1000302, ['login_date' => '0000-00-00 00:00:00']),
            $this->row(1000303, ['login_date' => null]),   // 舊版匯出檔沒有這欄
            $this->row(1000304, ['login_date' => '亂寫']),
        ]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();

        $want = Carbon::create(2024, 5, 1, 8, 30, 0, 'Asia/Taipei');
        $this->assertSame($want->getTimestamp(), $this->u(1000301)->last_login_at->getTimestamp(), '同一個時刻');
        $this->assertSame('2024-05-01 08:30:00', DB::table('users')->where('legacy_id', 1000301)->value('last_login_at')); // app.timezone＝台北：存原字串
        $this->assertNull($this->u(1000302)->last_login_at);
        $this->assertNull($this->u(1000303)->last_login_at);
        $this->assertNull($this->u(1000304)->last_login_at);
    }

    // app.timezone 換成 UTC 的話：照 UTC 存（台北 08:30 ＝ UTC 00:30）
    public function test_login_date_converted_when_app_timezone_is_utc(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->write([$this->row(1000311, ['login_date' => '2024-05-01 08:30:00'])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $this->assertSame('2024-05-01 00:30:00', DB::table('users')->where('legacy_id', 1000311)->value('last_login_at'));
    }

    // 增量同步：舊站比較舊的登入時間不蓋掉新版的；比較新的才更新
    public function test_incremental_sync_keeps_the_later_login(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->write([$this->row(1000321, ['login_date' => '2024-05-01 08:30:00']), $this->row(1000322, ['login_date' => '2024-05-01 08:30:00'])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        DB::table('users')->where('legacy_id', 1000321)->update(['last_login_at' => '2026-12-01 10:00:00']); // 公測期間在新版登入過

        $this->write([$this->row(1000321, ['login_date' => '2025-01-01 09:00:00']), $this->row(1000322, ['login_date' => '2026-12-05 21:15:00'])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
        $this->assertSame('2026-12-01 10:00:00', DB::table('users')->where('legacy_id', 1000321)->value('last_login_at'));
        $this->assertSame('2026-12-05 21:15:00', DB::table('users')->where('legacy_id', 1000322)->value('last_login_at'));
    }

    // 已經被當成停權匯入的「兩年沒登入關閉」（12/7 以前）：帶 complete1 的匯出檔同步一次就解除
    public function test_incremental_sync_lifts_wrongly_imported_dormant_suspension(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->write([$this->row(1000331, ['status' => -1, 'complete1' => null]), $this->row(1000332, ['status' => -2, 'complete1' => null])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $this->assertNotNull($this->u(1000331)->suspended_at); // 舊版匯出檔：分不出來，被當成停權

        $this->write([$this->row(1000331, ['status' => -1, 'complete1' => -1]), $this->row(1000332, ['status' => -2, 'complete1' => 1])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
        $u = $this->u(1000331);
        $this->assertNull($u->suspended_at, '兩年沒登入關閉：解除');
        $this->assertTrue((bool) $u->is_active);
        $this->assertTrue($u->legacy_dormant);
        $this->assertNotNull($this->u(1000332)->suspended_at, '真的封鎖：還是停權');
        $this->login(1000331)->assertRedirect();
        $this->assertAuthenticated();
    }

    // 一般會員在舊站被排程關掉（2 → -1）：新版不停權，只記舊站的值
    public function test_incremental_sync_does_not_suspend_newly_dormant_member(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->write([$this->row(1000341, ['status' => 2])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $this->write([$this->row(1000341, ['status' => -1, 'complete1' => -1, 'check_status' => 3])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
        $u = $this->u(1000341);
        $this->assertNull($u->suspended_at);
        $this->assertSame(-1, $u->legacy_status);
        $this->assertTrue($u->legacy_dormant);
    }

    // 兩年沒登入關閉的人在新版後台被停權：同步不會把它解掉，新版後台自己可以解除
    public function test_new_site_suspension_of_dormant_member_is_not_undone_by_sync(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->write([$this->row(1000351, ['status' => -1, 'complete1' => -1])]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $u = $this->u(1000351);
        $u->forceFill(['suspended_at' => now(), 'suspended_reason' => '新版後台停的', 'suspend_kind' => 'ban', 'suspend_prev_active' => true, 'is_active' => false])->save();

        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
        $this->assertNotNull($this->u(1000351)->suspended_at, '同步沒有解掉新版自己停的');
        $this->assertSame('新版後台停的', $this->u(1000351)->suspended_reason);

        $admin = User::factory()->create(['name' => '管理員', 'is_admin' => true]);
        Profile::create(['user_id' => $admin->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);
        $this->actingAs($admin)->get(route('admin.members.show', $u))->assertOk()->assertDontSee('這裡不能解除');
        $this->actingAs($admin)->post("/admin/members/{$u->id}/unsuspend")->assertRedirect();
        $this->assertNull($this->u(1000351)->suspended_at, '新版後台可以解除');
        $this->assertSame(1, AdminAction::where('action', 'unsuspend')->count());
    }
}
