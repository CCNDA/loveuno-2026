<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Friendship;
use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 舊站交友檔案沒完成（complete1 = 0）或本人關閉（-1、-2）的會員：跟舊站一樣，別人看不到（熊叔叔 2026-12-12 TG 甲
// 「跟舊站一樣：只顯示檔案完成且開著的」；他在 /friends 看到 Prayer、心願、janice- 這些關閉檔案的好友）。
// 舊站依據：member/show_profile.php 一般會員只能看 complete1 >= 1、member/search2021.php 只搜 complete1 = 1。
class LegacyProfileHiddenTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-pclosed-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    private function member(string $name, array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚', 'live_place' => '台北']);

        return $u;
    }

    private function viewer(): User
    {
        $u = User::factory()->create(['name' => '看的人']);
        Profile::create(['user_id' => $u->id, 'gender' => '男', 'birth_year' => 1990, 'marital' => '未婚', 'live_place' => '台北', 'pref_gender' => '女']);

        return $u;
    }

    // 舊站匯出的一位會員（欄位同 LegacyDormantImportTest）；值是 null 的鍵拿掉（模擬舊版匯出檔沒有那一欄）
    private function row(int $id, array $over = []): array
    {
        $row = array_merge([
            'legacy_id' => $id, 'status' => 2, 'complete1' => 1, 'check_status' => 0, 'login_date' => '0000-00-00 00:00:00',
            'email' => "p{$id}@example.com", 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
            'nickname' => "會員{$id}", 'gender' => '女', 'birth_year' => 1990, 'live_place' => '', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => null, 'photo' => null,
        ], $over);
        if ($row['status'] === -1 && ($row['complete1'] ?? null) === -1 && ! array_key_exists('dormant_mailed_at', $over)) {
            $row += ['dormant_queued_at' => '2026-01-01 04:30:00', 'dormant_mailed_at' => '2026-01-01 05:30:00'];
        }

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

    public function test_hidden_from_friends_lists_and_profile_page(): void
    {
        $viewer = $this->viewer();
        $open = $this->member('檔案開著小明');
        $closed = $this->member('關閉檔案小華', ['legacy_id' => 1000951, 'legacy_profile_hidden' => true]);
        Friendship::raise($viewer, $open, 2);
        Friendship::raise($viewer, $closed, 2);
        Diary::factory()->create(['user_id' => $open->id, 'title' => '小明的日記']);
        Diary::factory()->create(['user_id' => $closed->id, 'title' => '小華的日記']);

        // 熊叔叔回報的那一頁
        $this->actingAs($viewer)->get('/friends')->assertOk()->assertSee('檔案開著小明')->assertDontSee('關閉檔案小華');
        // 認識朋友（列表＋用名字搜）、首頁（推薦、日記牆）
        $this->actingAs($viewer)->get('/members')->assertOk()->assertSee('檔案開著小明')->assertDontSee('關閉檔案小華');
        $this->actingAs($viewer)->get('/members?name=' . urlencode('小華'))->assertOk()->assertDontSee('關閉檔案小華');
        $this->actingAs($viewer)->get('/')->assertOk()->assertSee('小明的日記')->assertDontSee('小華的日記');
        // 個人頁：別人 404；管理員、本人看得到（舊站 show_profile.php 也讓管理員看）
        $this->actingAs($viewer)->get("/members/{$closed->id}")->assertNotFound();
        $admin = $this->member('管理員', ['is_admin' => true]);
        $this->actingAs($admin)->get("/members/{$closed->id}")->assertOk()->assertSee('關閉檔案小華');
        // 後台會員頁寫明為什麼別人看不到
        $this->actingAs($admin)->get("/admin/members/{$closed->id}")->assertOk()->assertSee('舊站交友檔案沒完成或本人關閉了');
        $this->actingAs($closed)->get("/members/{$closed->id}")->assertOk();
        // 日記單篇（DiaryController 只載部分欄位，新欄位也要帶到）
        $this->assertFalse(Diary::where('user_id', $closed->id)->first()->isReachableBy($viewer));
    }

    public function test_import_sets_flag_from_complete1(): void
    {
        $this->import([
            $this->row(1000961, ['complete1' => 1]),
            $this->row(1000962, ['complete1' => -1]),          // 本人關閉（原本完成）
            $this->row(1000963, ['complete1' => -2]),          // 本人關閉（原本沒完成）
            $this->row(1000964, ['complete1' => 0]),           // 沒填完
            $this->row(1000965, ['status' => -1, 'complete1' => -1]), // 兩年沒登入關閉：走 dormant 的規則，不算這裡
            $this->row(1000966, ['complete1' => null]),        // 舊版匯出檔沒有 complete1：不知道，不藏
        ]);

        $this->assertFalse($this->u(1000961)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000962)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000963)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000964)->legacy_profile_hidden);
        $this->assertFalse($this->u(1000965)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000965)->legacy_dormant_hidden);
        $this->assertFalse($this->u(1000966)->legacy_profile_hidden);
    }

    public function test_sync_follows_old_site_open_and_close(): void
    {
        config(['loveuno.beta_audit' => true]); // 同步（--update-from-legacy）要開公測稽核，同 LegacyDormantImportTest
        $this->import([$this->row(1000971, ['complete1' => 1]), $this->row(1000972, ['complete1' => -1]), $this->row(1000973, ['complete1' => -1])]);

        // 舊站：971 關閉檔案、972 開啟檔案；973 這次的匯出檔沒有 complete1（不改）
        $this->import([$this->row(1000971, ['complete1' => -1]), $this->row(1000972, ['complete1' => 1]), $this->row(1000973, ['complete1' => null])], true);

        $this->assertTrue($this->u(1000971)->legacy_profile_hidden);
        $this->assertFalse($this->u(1000972)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000973)->legacy_profile_hidden);
    }

    // 熊叔叔 2026-12-12 TG 甲（小布審 A1）：舊站「沒填完」的人在新版把基本資料填完就出現；本人關閉的不會
    private function fillBasic(User $u): void
    {
        $this->actingAs($u);
        $u->profile()->firstOrFail()->update(['live_place' => '台北', 'job' => '老師', 'faith' => '基督徒', 'marital' => '未婚', 'children' => '無',
            'education' => '大學', 'blood_type' => 'O', 'smoking' => '不抽', 'drinking' => '不喝']);
    }

    public function test_incomplete_member_reappears_after_completing_basic_profile_on_new_site(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->import([$this->row(1000981, ['complete1' => 0]), $this->row(1000982, ['complete1' => -1])]);
        $incomplete = $this->u(1000981);
        $closed = $this->u(1000982);
        $this->assertTrue($incomplete->legacy_profile_hidden);
        $this->assertSame(0, $incomplete->legacy_profile_state);

        // 只填一半：還是藏著
        $this->actingAs($incomplete);
        $incomplete->profile()->firstOrFail()->update(['job' => '老師']);
        $this->assertTrue($incomplete->fresh()->legacy_profile_hidden);

        $this->fillBasic($incomplete);
        $this->fillBasic($closed);
        $this->assertFalse($incomplete->fresh()->legacy_profile_hidden);
        $this->assertNotNull($incomplete->fresh()->legacy_profile_opened_at);
        $this->assertTrue($closed->fresh()->legacy_profile_hidden, '本人在舊站關閉檔案的，新版填資料也不會出現');

        // 下一次同步（舊站還是 0、-1）：不會把填完的人藏回去
        auth()->logout();
        $this->import([$this->row(1000981, ['complete1' => 0]), $this->row(1000982, ['complete1' => -1])], true);
        $this->assertFalse($this->u(1000981)->legacy_profile_hidden);
        $this->assertTrue($this->u(1000982)->legacy_profile_hidden);
    }

    // 小布 12/12 審 B1：上線前（還沒有 legacy_profile_state、saved 不會動）就在新版填完的人，上線後跑一次同步就出現
    public function test_member_who_completed_before_release_reappears_after_sync(): void
    {
        config(['loveuno.beta_audit' => true]);
        $this->import([$this->row(1001001, ['complete1' => 0]), $this->row(1001002, ['complete1' => 0]), $this->row(1001003, ['complete1' => -2])]);
        // 模擬上線前：三欄都還沒有值
        \Illuminate\Support\Facades\DB::table('users')->whereIn('legacy_id', [1001001, 1001002, 1001003])
            ->update(['legacy_profile_hidden' => false, 'legacy_profile_state' => null, 'legacy_profile_opened_at' => null]);
        $this->fillBasic($this->u(1001001));                    // 本人在新版填完
        $this->fillBasic($this->u(1001003));                    // 本人關閉的：填完也不出現
        $admin = $this->member('管理員', ['is_admin' => true]);
        $this->actingAs($admin);                                // 管理員替 1001002 填：不算
        $this->u(1001002)->profile()->firstOrFail()->update(['live_place' => '台北', 'job' => '老師', 'faith' => '基督徒', 'marital' => '未婚',
            'children' => '無', 'education' => '大學', 'blood_type' => 'O', 'smoking' => '不抽', 'drinking' => '不喝']);
        $this->assertNull($this->u(1001001)->legacy_profile_opened_at, '上線前 state 是 null，saved 不會動');
        auth()->logout();

        $this->import([$this->row(1001001, ['complete1' => 0]), $this->row(1001002, ['complete1' => 0]), $this->row(1001003, ['complete1' => -2])], true);
        $this->assertFalse($this->u(1001001)->legacy_profile_hidden);
        $this->assertNotNull($this->u(1001001)->legacy_profile_opened_at);
        $this->assertTrue($this->u(1001002)->legacy_profile_hidden, '管理員填的不算');
        $this->assertTrue($this->u(1001003)->legacy_profile_hidden, '本人關閉的不出現');
    }

    public function test_admin_or_sync_filling_profile_does_not_unhide(): void
    {
        $this->import([$this->row(1000991, ['complete1' => 0])]);
        $u = $this->u(1000991);
        $admin = $this->member('管理員', ['is_admin' => true]);
        $this->actingAs($admin);
        $u->profile()->firstOrFail()->update(['live_place' => '台北', 'job' => '老師', 'faith' => '基督徒', 'marital' => '未婚', 'children' => '無',
            'education' => '大學', 'blood_type' => 'O', 'smoking' => '不抽', 'drinking' => '不喝']);
        $this->assertTrue($u->fresh()->legacy_profile_hidden, '只有本人填完才算');
    }
}
