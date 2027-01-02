<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Friendship;
use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 舊站兩年沒登入關閉的人：新狀態做好之前先藏起來，跟舊站一樣（熊叔叔 2026-12-07 TG 甲）。
// 列表、推薦、好友、日記牆都不出現，個人頁別人打不開（舊站 show_profile.php complete1<1 一般會員打不開、管理員看得到）；
// 本人登入成功就重新出現。
class LegacyDormantHiddenTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚', 'live_place' => '台北']);

        return $u;
    }

    // 看的人：男、交友條件找女（沒設交友條件不列人，11/4）
    private function viewer(): User
    {
        $u = User::factory()->create(['name' => '看的人']);
        Profile::create(['user_id' => $u->id, 'gender' => '男', 'birth_year' => 1990, 'marital' => '未婚', 'live_place' => '台北', 'pref_gender' => '女']);

        return $u;
    }

    private function dormant(string $name = '久未登入的人'): User
    {
        return $this->member($name, ['legacy_id' => 1000901, 'legacy_status' => -1, 'legacy_dormant' => true, 'legacy_dormant_hidden' => true]);
    }

    public function test_hidden_from_every_list_and_profile_page(): void
    {
        $viewer = $this->viewer();
        $shown = $this->member('一般會員小明');
        $gone = $this->dormant('久未登入小華');
        Friendship::raise($viewer, $shown, 1);
        Friendship::raise($viewer, $gone, 1);
        Diary::factory()->create(['user_id' => $shown->id, 'title' => '小明的日記']);
        Diary::factory()->create(['user_id' => $gone->id, 'title' => '小華的日記']);

        // 認識朋友（列表＋搜尋）
        $this->actingAs($viewer)->get('/members')->assertOk()->assertSee('一般會員小明')->assertDontSee('久未登入小華');
        $this->actingAs($viewer)->get('/members?name=' . urlencode('小華'))->assertOk()->assertDontSee('久未登入小華');
        // 首頁：好友推薦、歡迎新朋友、日記牆
        $this->actingAs($viewer)->get('/')->assertOk()->assertSee('小明的日記')->assertSee('一般會員小明')->assertDontSee('久未登入小華')->assertDontSee('小華的日記');
        // 我的好友
        $this->actingAs($viewer)->get('/friends')->assertOk()->assertSee('一般會員小明')->assertDontSee('久未登入小華');
        // 個人頁直接打網址：別人 404，管理員、本人看得到
        $this->actingAs($viewer)->get("/members/{$gone->id}")->assertNotFound();
        $this->actingAs($viewer)->get("/members/{$shown->id}")->assertOk();
        $admin = $this->member('管理員', ['is_admin' => true]);
        $this->actingAs($admin)->get("/members/{$gone->id}")->assertOk()->assertSee('久未登入小華');
        $this->actingAs($gone)->get("/members/{$gone->id}")->assertOk();
        // 日記單篇
        $diary = Diary::where('user_id', $gone->id)->first();
        $this->assertFalse($diary->isReachableBy($viewer));
        $this->assertTrue($diary->isReachableBy($gone));
    }

    public function test_reappears_after_logging_in(): void
    {
        $viewer = $this->viewer();
        $gone = $this->member('久未登入小華', ['email' => 'back@example.com', 'password' => 'secret-pass', 'legacy_id' => 1000902,
            'legacy_status' => -1, 'legacy_dormant' => true, 'legacy_dormant_hidden' => true]);

        $this->post('/login', ['email' => 'back@example.com', 'password' => 'secret-pass'])->assertRedirect();
        $this->assertAuthenticatedAs($gone);
        $this->assertTrue($gone->fresh()->legacy_dormant_hidden, '信箱還沒重新驗證：先藏著');
        $this->assertTrue($gone->fresh()->legacy_dormant, '舊站的事實照樣記著');
        $this->post('/logout');
        // 太久沒登入：要先重新驗證信箱，別人才看得到（熊叔叔 2027-01-02）
        $this->actingAs($viewer)->get('/members')->assertDontSee('久未登入小華');
        $gone->fresh()->markEmailAsVerified();

        $this->actingAs($viewer)->get('/members')->assertSee('久未登入小華');
        $this->actingAs($viewer)->get("/members/{$gone->id}")->assertOk();
    }

    // 匯入：久未登入關閉的人一進來就藏；回來登入後，同步（舊站還是 -1）不會再把他藏回去
    public function test_import_hides_and_sync_does_not_rehide_after_login(): void
    {
        Storage::fake('avatars');
        config(['loveuno.beta_audit' => true]);
        BetaChangeRecorder::$importing = false;
        $dir = sys_get_temp_dir() . '/lu-hidden-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $row = fn (int $status, int $c1) => ['legacy_id' => 1000903, 'status' => $status, 'complete1' => $c1, 'check_status' => 3,
            'login_date' => '2023-01-02 03:04:05', 'dormant_queued_at' => '2025-01-03 04:30:00', 'dormant_mailed_at' => '2025-01-03 05:30:00', 'email' => 'imp@example.com', 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
            'nickname' => '匯入的人', 'gender' => '女', 'birth_year' => 1990, 'live_place' => '', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => null, 'photo' => null];
        $write = fn (array $r) => file_put_contents("{$dir}/export.json", json_encode(['members' => [$r]], JSON_UNESCAPED_UNICODE));
        try {
            $write($row(-1, -1));
            $this->artisan('legacy:import-export', ['dir' => $dir])->assertSuccessful();
            $u = User::where('legacy_id', 1000903)->first();
            $this->assertTrue($u->legacy_dormant_hidden);
            $this->assertFalse($u->isVisibleToOthers());

            $this->post('/login', ['email' => 'imp@example.com', 'password' => 'old-pass'])->assertRedirect();
            $this->post('/logout');
            $this->assertTrue($u->fresh()->legacy_dormant_hidden, '信箱還沒重新驗證：先藏著');
            $u->fresh()->markEmailAsVerified();
            $this->assertFalse($u->fresh()->legacy_dormant_hidden);

            $this->artisan('legacy:import-export', ['dir' => $dir, '--update-from-legacy' => true])->assertSuccessful();
            $this->assertFalse($u->fresh()->legacy_dormant_hidden, '舊站還是同一個關閉狀態：不藏回去');

            // 一般會員被舊站排程關掉（狀態真的變了）、新版也沒有最近的登入：藏起來
            DB::table('users')->where('id', $u->id)->update(['legacy_status' => 2, 'legacy_dormant' => false, 'last_login_at' => null]);
            $this->artisan('legacy:import-export', ['dir' => $dir, '--update-from-legacy' => true])->assertSuccessful();
            $this->assertTrue($u->fresh()->legacy_dormant_hidden);
        } finally {
            @unlink("{$dir}/export.json");
            @rmdir($dir);
            BetaChangeRecorder::$importing = false;
        }
    }
}
