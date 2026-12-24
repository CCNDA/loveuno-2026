<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\InactiveReminder;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 舊站久未登入三段（h2019/inactive_stages.php，1.3.32）已寄過的段，匯入／同步帶進新版 inactive_stage，
// 新版開 LOVEUNO_INACTIVE_STAGES_ENABLED 時不重寄（小布 12/20 審 c8cdee5 C；Asana 1221682184036567）
class InactiveLegacyStageTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        Notification::fake();
        Mail::fake();
        BetaChangeRecorder::$importing = false;
        $this->travelTo(Carbon::parse('2026-12-23 04:30:00', config('app.timezone')));
        config(['loveuno.inactive_stages.enabled' => true, 'loveuno.contact_email' => 'admin@example.test', 'loveuno.beta_audit' => true]);
        $this->dir = sys_get_temp_dir() . '/lu-inactcs-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    // 舊站時間字串（台北時間）：幾天前
    private function ago(int $days): string
    {
        return now()->subDays($days)->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s');
    }

    private function row(int $id, array $over = []): array
    {
        $row = array_merge([
            'legacy_id' => $id, 'status' => 2, 'complete1' => 1, 'check_status' => 0, 'login_date' => $this->ago(200),
            'email' => "i{$id}@example.com", 'password_hash' => password_hash('old-pass', PASSWORD_BCRYPT),
            'nickname' => "會員{$id}", 'gender' => '女', 'birth_year' => 1990, 'live_place' => '', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => null, 'photo' => null,
        ], $over);

        return array_filter($row, fn ($v) => $v !== null);
    }

    private function import(array $rows, bool $update = false): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => $rows], JSON_UNESCAPED_UNICODE));
        $args = ['dir' => $this->dir] + ($update ? ['--update-from-legacy' => true] : []);
        $this->artisan('legacy:import-export', $args)->assertSuccessful();
    }

    private function u(int $id): User
    {
        return User::withoutGlobalScopes()->where('legacy_id', $id)->firstOrFail();
    }

    private function runStages(): void
    {
        $this->artisan('members:inactive-stages')->assertSuccessful();
    }

    public function test_half_year_already_mailed_on_old_site_is_not_mailed_again(): void
    {
        $this->import([
            $this->row(1000301, ['check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(19), 'inactive_mail_sent_at' => $this->ago(18)]),
            $this->row(1000302), // 對照：同樣 200 天沒登入，舊站還沒寄
        ]);
        $sent = $this->u(1000301);
        $this->assertSame(1, (int) $sent->inactive_stage);
        $this->assertSame($this->ago(18), Carbon::parse($sent->inactive_stage_at)->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s'));
        $this->assertSame(0, (int) $this->u(1000302)->inactive_stage);

        $this->runStages();

        Notification::assertNotSentTo($this->u(1000301), InactiveReminder::class);
        Notification::assertSentTo($this->u(1000302), InactiveReminder::class, fn ($n) => $n->stage === 1);
        $this->assertSame(1, (int) $this->u(1000301)->inactive_stage); // resetReturned 沒把他歸 0
    }

    public function test_one_year_already_mailed_on_old_site_is_not_mailed_again(): void
    {
        $this->import([
            $this->row(1000311, ['login_date' => $this->ago(400), 'check_status' => 2, 'inactive_mail_class' => 2, 'inactive_mail_queued_at' => $this->ago(30), 'inactive_mail_sent_at' => $this->ago(30)]),
            $this->row(1000312, ['login_date' => $this->ago(400)]),
        ]);
        $this->assertSame(2, (int) $this->u(1000311)->inactive_stage);

        $this->runStages();

        Notification::assertNotSentTo($this->u(1000311), InactiveReminder::class);
        Notification::assertSentTo($this->u(1000312), InactiveReminder::class, fn ($n) => $n->stage === 2);
    }

    // 排了還沒寄（send = 0，舊站排程會寄）：一樣算
    public function test_queued_not_yet_sent_counts(): void
    {
        $this->import([$this->row(1000321, ['check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(0)])]);
        $this->assertSame(1, (int) $this->u(1000321)->inactive_stage);
        $this->runStages();
        Notification::assertNotSentTo($this->u(1000321), InactiveReminder::class);
    }

    // clean_6month 把 check_status 歸 0 了，寄信紀錄還在：照信算半年，一年那封照常寄
    public function test_mail_record_counts_after_check_status_was_cleared(): void
    {
        $this->import([$this->row(1000331, ['login_date' => $this->ago(370), 'check_status' => 0, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(190), 'inactive_mail_sent_at' => $this->ago(190)])]);
        $this->assertSame(1, (int) $this->u(1000331)->inactive_stage);
        $this->runStages();
        Notification::assertSentTo($this->u(1000331), InactiveReminder::class, fn ($n) => $n->stage === 2);
        Notification::assertNotSentTo($this->u(1000331), InactiveReminder::class, fn ($n) => $n->stage === 1);
    }

    // 舊站兩年（check_status 3，退回未認證、不寄信）只記到一年：新版第三段照樣藏起來，不寄信
    public function test_two_year_on_old_site_maps_to_year_and_new_site_still_hides(): void
    {
        $this->import([$this->row(1000341, ['login_date' => $this->ago(800), 'check_status' => 3])]);
        $u = $this->u(1000341);
        $this->assertSame(2, (int) $u->inactive_stage);
        $this->assertSame($this->ago(800), Carbon::parse($u->inactive_stage_at)->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s'));

        $this->runStages();
        $u = $this->u(1000341);
        $this->assertSame(3, (int) $u->inactive_stage);
        $this->assertTrue((bool) $u->legacy_dormant_hidden);
        Notification::assertNotSentTo($u, InactiveReminder::class);
    }

    // 舊站寄信後回來登入過（舊站登入不清 check_status）：不帶
    public function test_logged_in_on_old_site_after_mail_is_not_marked(): void
    {
        $this->import([$this->row(1000351, ['login_date' => $this->ago(5), 'check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(20), 'inactive_mail_sent_at' => $this->ago(20)])]);
        $this->assertSame(0, (int) $this->u(1000351)->inactive_stage);
        $this->assertNull($this->u(1000351)->inactive_stage_at);
    }

    // 只有 check_status、沒有信：最後登入沒超過那一段的天數＝回來過，不帶（小布 12/23 審 15bbab6）
    public function test_check_status_only_with_recent_login_is_not_marked(): void
    {
        $this->import([
            $this->row(1000401, ['login_date' => $this->ago(5), 'check_status' => 3]),
            $this->row(1000402, ['login_date' => $this->ago(100), 'check_status' => 1]),
            $this->row(1000403, ['login_date' => $this->ago(800), 'check_status' => 3]), // 對照：真的兩年多沒登入
        ]);
        $this->assertSame(0, (int) $this->u(1000401)->inactive_stage);
        $this->assertSame(0, (int) $this->u(1000402)->inactive_stage);
        $this->assertSame(2, (int) $this->u(1000403)->inactive_stage);
    }

    // check_status 3、最近登入、最後一封是很久以前的半年信：信之後登入過，不帶
    public function test_old_mail_then_recent_login_is_not_marked(): void
    {
        $this->import([$this->row(1000411, ['login_date' => $this->ago(5), 'check_status' => 3, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(900), 'inactive_mail_sent_at' => $this->ago(900)])]);
        $this->assertSame(0, (int) $this->u(1000411)->inactive_stage);
        $this->assertNull($this->u(1000411)->inactive_stage_at);
    }

    // 新版自己走到比較高的段：不往下改
    public function test_never_lowers_a_higher_new_site_stage(): void
    {
        $this->import([$this->row(1000361, ['login_date' => $this->ago(400)])]);
        DB::table('users')->where('legacy_id', 1000361)->update(['inactive_stage' => 2, 'inactive_stage_at' => now()->subDays(3)]);

        $this->import([$this->row(1000361, ['login_date' => $this->ago(400), 'check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(200), 'inactive_mail_sent_at' => $this->ago(200)])], true);

        $this->assertSame(2, (int) $this->u(1000361)->inactive_stage);
    }

    // 每 15 分鐘的增量同步：舊站剛寄出的段帶進來；同步再跑也不變（不會跟 resetReturned 來回翻）
    public function test_incremental_sync_brings_new_stage_and_is_stable(): void
    {
        $this->import([$this->row(1000371)]);
        $this->assertSame(0, (int) $this->u(1000371)->inactive_stage);

        $mailed = $this->row(1000371, ['check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(1), 'inactive_mail_sent_at' => $this->ago(1)]);
        $this->import([$mailed], true);
        $this->assertSame(1, (int) $this->u(1000371)->inactive_stage);

        $this->runStages();
        $this->import([$mailed], true);
        $this->assertSame(1, (int) $this->u(1000371)->inactive_stage);
        Notification::assertNotSentTo($this->u(1000371), InactiveReminder::class);
    }

    // 寄信後在新版登入：新版歸 0，下一次同步不再帶回去
    public function test_new_site_login_after_mail_is_not_overwritten_by_sync(): void
    {
        $mailed = $this->row(1000381, ['check_status' => 1, 'inactive_mail_class' => 1, 'inactive_mail_queued_at' => $this->ago(10), 'inactive_mail_sent_at' => $this->ago(10)]);
        $this->import([$mailed]);
        $this->assertSame(1, (int) $this->u(1000381)->inactive_stage);

        DB::table('users')->where('legacy_id', 1000381)->update(['last_login_at' => now()->subDay()]);
        $this->runStages(); // resetReturned 歸 0
        $this->assertSame(0, (int) $this->u(1000381)->inactive_stage);

        $this->import([$mailed], true);
        $this->assertSame(0, (int) $this->u(1000381)->inactive_stage);
    }

    // 舊版匯出檔（沒有 inactive_mail_* 欄）只有 check_status 也帶，時間用舊站最後登入
    public function test_old_export_without_mail_fields_uses_check_status(): void
    {
        $this->import([$this->row(1000391, ['check_status' => 1])]);
        $u = $this->u(1000391);
        $this->assertSame(1, (int) $u->inactive_stage);
        $this->assertSame($this->ago(200), Carbon::parse($u->inactive_stage_at)->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s'));
        $this->runStages();
        Notification::assertNotSentTo($this->u(1000391), InactiveReminder::class);
    }

    // 只靠 check_status、最後登入剛好在滿 180 天那天（比現在的時刻晚）：跟 window() 一樣算到那天結束，要帶（小雙 12/24 審 a79bae0）
    public function test_check_status_only_boundary_day_matches_window(): void
    {
        $at = fn (int $days, string $hm) => now()->subDays($days)->setTimeFromTimeString($hm)->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s');
        $this->import([
            $this->row(1000421, ['login_date' => $at(180, '23:00'), 'check_status' => 1]),
            $this->row(1000422, ['login_date' => $at(179, '00:30'), 'check_status' => 1]), // 對照：還不滿 180 天
        ]);
        $this->assertSame(1, (int) $this->u(1000421)->inactive_stage);
        $this->assertSame(0, (int) $this->u(1000422)->inactive_stage);
    }
}
