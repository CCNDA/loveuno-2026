<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\InactiveReminder;
use App\Notifications\InactiveStagesSummary;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 久未登入三段排程（Asana 1221086075491638；規則照舊站 fix/inactive-login-stages，熊叔叔 2026-12-17 TG 甲）
class InactiveStagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        $this->travelTo(now()->setTime(4, 30));
        config(['loveuno.inactive_stages.enabled' => true, 'loveuno.contact_email' => 'admin@example.test']);
    }

    private function idle(int $days, array $over = []): User
    {
        return User::factory()->create(['last_login_at' => now()->subDays($days)] + $over);
    }

    private function run_(array $args = []): void
    {
        $this->artisan('members:inactive-stages', $args)->assertSuccessful();
    }

    public function test_off_by_default_does_nothing(): void
    {
        config(['loveuno.inactive_stages.enabled' => false]);
        $u = $this->idle(200);
        $v = $this->idle(800);

        $this->run_();

        $this->assertSame(0, (int) $u->fresh()->inactive_stage);
        $this->assertFalse((bool) $v->fresh()->legacy_dormant_hidden);
        Notification::assertNothingSent();
    }

    public function test_config_default_is_off(): void
    {
        $cfg = require base_path('config/loveuno.php');
        $this->assertSame([1 => 7, 2 => 10, 3 => 33], $cfg['inactive_stages']['limits']);
        $this->assertFalse($cfg['inactive_stages']['enabled']);
    }

    public function test_half_year_mails_once_and_stays_visible(): void
    {
        $u = $this->idle(200);
        $recent = $this->idle(179);

        $this->run_();

        $u->refresh();
        $this->assertSame(1, (int) $u->inactive_stage);
        $this->assertTrue($u->isVisibleToOthers());
        Notification::assertSentTo($u, InactiveReminder::class, fn ($n) => $n->stage === 1);
        Notification::assertNotSentTo($recent, InactiveReminder::class);
        $this->assertSame(0, (int) $recent->fresh()->inactive_stage);

        $this->run_(); // 第二天再跑不再寄
        Notification::assertSentToTimes($u, InactiveReminder::class, 1);
    }

    public function test_one_year_hides_and_mails(): void
    {
        $u = $this->idle(400);
        $closed = $this->idle(400, ['legacy_profile_hidden' => true]); // 檔案沒開的不處理（舊站 complete1 = 1 才算）

        $this->run_();

        $u->refresh();
        $this->assertSame(2, (int) $u->inactive_stage);
        $this->assertFalse($u->isVisibleToOthers());
        $this->assertSame(0, User::active()->whereKey($u->id)->count());
        Notification::assertSentTo($u, InactiveReminder::class, fn ($n) => $n->stage === 2);
        Notification::assertNotSentTo($closed, InactiveReminder::class);
        $this->assertSame(0, (int) $closed->fresh()->inactive_stage);
    }

    public function test_two_years_hides_without_mail(): void
    {
        $u = $this->idle(731);
        $closed = $this->idle(900, ['legacy_profile_hidden' => true]); // 兩年不看檔案開關

        $this->run_();

        foreach ([$u, $closed] as $x) {
            $x->refresh();
            $this->assertSame(3, (int) $x->inactive_stage);
            $this->assertTrue((bool) $x->legacy_dormant_hidden);
        }
        Notification::assertNotSentTo($u, InactiveReminder::class);
        Notification::assertNotSentTo($closed, InactiveReminder::class);
    }

    public function test_half_year_mailed_then_one_year_later_goes_to_stage_two(): void
    {
        $u = $this->idle(364);
        $this->run_();
        $this->assertSame(1, (int) $u->fresh()->inactive_stage);

        $this->travel(2)->days();
        $this->run_();
        $this->assertSame(2, (int) $u->fresh()->inactive_stage);
        Notification::assertSentToTimes($u, InactiveReminder::class, 2);
    }

    public function test_excluded_members_untouched(): void
    {
        $skip = [
            $this->idle(800, ['is_admin' => true]),
            $this->idle(800, ['is_super_admin' => true]),
            $this->idle(800, ['is_demo' => true]),
            $this->idle(800, ['is_active' => false]),
            $this->idle(800, ['suspended_at' => now()->subDay()]),
            $this->idle(800, ['deleted_at' => now()->subDay()]),
            User::factory()->create(['last_login_at' => null]),
        ];

        $this->run_();

        foreach ($skip as $x) {
            $x->refresh();
            $this->assertSame(0, (int) $x->inactive_stage, "#{$x->id}");
            $this->assertFalse((bool) $x->legacy_dormant_hidden, "#{$x->id}");
        }
        Notification::assertNothingSentTo($skip);
    }

    public function test_daily_limits_and_order(): void
    {
        $half = collect(range(0, 8))->map(fn ($i) => $this->idle(200 + $i)); // 9 人，上限 7，舊的先
        config(['loveuno.inactive_stages.limits.2' => 1]);
        $older = $this->idle(500);
        $newer = $this->idle(370); // 一年那段近的先（舊站 login_date DESC）

        $this->run_();

        $done = $half->filter(fn ($u) => (int) $u->fresh()->inactive_stage === 1);
        $this->assertCount(7, $done);
        $this->assertSame(0, (int) $half[0]->fresh()->inactive_stage); // 最近的兩個（200、201 天）留到明天
        $this->assertSame(0, (int) $half[1]->fresh()->inactive_stage);
        $this->assertSame(2, (int) $newer->fresh()->inactive_stage);
        $this->assertSame(0, (int) $older->fresh()->inactive_stage);
    }

    public function test_login_restores_and_resets_stage(): void
    {
        $u = $this->idle(400);
        $this->run_();
        $this->assertFalse($u->fresh()->isVisibleToOthers());

        $this->travel(1)->hours();
        $u->fresh()->markLoggedIn();
        $this->assertTrue($u->fresh()->isVisibleToOthers());

        $this->run_();
        $this->assertSame(0, (int) $u->fresh()->inactive_stage);
        $this->assertNull($u->fresh()->inactive_stage_at);
    }

    public function test_summary_goes_to_admin_with_ids_only(): void
    {
        $u = $this->idle(200);
        $v = $this->idle(800);

        $this->run_();

        Notification::assertSentOnDemand(InactiveStagesSummary::class, function ($n, $channels, $notifiable) use ($u, $v) {
            $mail = $n->toMail($notifiable);
            $text = implode("\n", $mail->introLines);

            return $notifiable instanceof AnonymousNotifiable
                && $notifiable->routes['mail'] === 'admin@example.test'
                && str_contains($text, '#' . $u->id) && str_contains($text, '#' . $v->id)
                && ! str_contains($text, $u->email);
        });
    }

    public function test_nothing_to_do_sends_no_summary(): void
    {
        $this->idle(10);
        $this->run_();
        Notification::assertNothingSent();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $u = $this->idle(200);
        $this->artisan('members:inactive-stages', ['--dry-run' => true])
            ->expectsOutputToContain('（試跑）第 1 段：1 人 ' . $u->id)
            ->assertSuccessful();
        $this->assertSame(0, (int) $u->fresh()->inactive_stage);
        Notification::assertNothingSent();
    }

    public function test_reminder_mail_content(): void
    {
        $u = $this->idle(200, ['name' => '小明']);
        $half = (new InactiveReminder(1))->toMail($u);
        $year = (new InactiveReminder(2))->toMail($u);

        $this->assertSame('[愛諾園通知] 半年不見了，最近過得好嗎？', $half->subject);
        $this->assertSame('[愛諾園通知] 一年未登入提醒通知', $year->subject);
        $this->assertStringContainsString('小明', $half->greeting);
        $this->assertStringContainsString('創世記 2:18', implode('', $half->introLines));
        $this->assertStringContainsString('搜尋不到', implode('', $year->introLines));
        $this->assertSame(route('login'), $half->actionUrl);
    }

    public function test_bounced_member_gets_no_mail(): void
    {
        $u = $this->idle(200, ['email_bounced_at' => now()->subDays(3)]);
        $this->run_();
        $this->assertSame(1, (int) $u->fresh()->inactive_stage);
        $this->assertNull($u->fresh()->routeNotificationForMail(new InactiveReminder(1)));
    }

    public function test_scheduled_daily_at_0430(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'members:inactive-stages'));
        $this->assertCount(1, $events);
        $this->assertSame('30 4 * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }

    // 小鹿 12/20 反例：兩支同時跑，都在候選查詢拿到同一個 inactive_stage=0 的人，之後才各自 apply。
    // 兩支各拿一份候選名單（模擬交錯），第一支領取後，第二支拿舊名單 apply 要領不到、不寄。
    public function test_two_runs_with_same_candidate_mail_only_once(): void
    {
        $u = $this->idle(200);
        $now = now();
        $a = \App\Console\Commands\InactiveStages::candidates(1, $now)->get();
        $b = \App\Console\Commands\InactiveStages::candidates(1, $now)->get();
        $this->assertSame([$u->id], $a->pluck('id')->all());
        $this->assertSame([$u->id], $b->pluck('id')->all());

        $this->assertTrue(\App\Console\Commands\InactiveStages::apply($a->first(), 1, $now));
        $this->assertFalse(\App\Console\Commands\InactiveStages::apply($b->first(), 1, $now));

        Notification::assertSentToTimes($u, InactiveReminder::class, 1);
        $this->assertSame(1, (int) $u->fresh()->inactive_stage);
    }

    // 小鹿 12/20 第二輪反例：排程查完名單後會員登入了，再拿舊名單 apply → 不寄、不設段數、不藏
    public function test_member_who_logs_in_after_candidate_query_is_not_claimed(): void
    {
        $half = $this->idle(200);
        $year = $this->idle(400);
        $now = now();
        $a = \App\Console\Commands\InactiveStages::candidates(1, $now)->get()->first();
        $b = \App\Console\Commands\InactiveStages::candidates(2, $now)->get()->first();
        $this->assertSame([$half->id, $year->id], [$a->id, $b->id]);

        $half->forceFill(['last_login_at' => now()])->save();   // 查完名單才登入
        $year->forceFill(['last_login_at' => now()])->save();

        $this->assertFalse(\App\Console\Commands\InactiveStages::apply($a, 1, $now));
        $this->assertFalse(\App\Console\Commands\InactiveStages::apply($b, 2, $now));
        Notification::assertNothingSent();
        $this->assertSame(0, (int) $half->fresh()->inactive_stage);
        $this->assertSame(0, (int) $year->fresh()->inactive_stage);
        $this->assertFalse((bool) $year->fresh()->legacy_dormant_hidden, '一年那段不能被藏起來');
    }

    // 查完名單後被停權／刪除，也一樣領不到
    public function test_member_suspended_after_candidate_query_is_not_claimed(): void
    {
        $u = $this->idle(200);
        $a = \App\Console\Commands\InactiveStages::candidates(1, now())->get()->first();
        $u->forceFill(['suspended_at' => now()])->save();
        $this->assertFalse(\App\Console\Commands\InactiveStages::apply($a, 1, now()));
        Notification::assertNothingSent();
    }

    // 領不到的人也不列進給管理員的摘要
    public function test_lost_claim_not_listed_in_summary(): void
    {
        $u = $this->idle(200);
        $stale = \App\Console\Commands\InactiveStages::candidates(1, now())->get()->first();
        \App\Models\User::whereKey($u->id)->update(['inactive_stage' => 1, 'inactive_stage_at' => now()]);

        $this->assertFalse(\App\Console\Commands\InactiveStages::apply($stale, 1, now()));
        Notification::assertNotSentTo($u, InactiveReminder::class);
    }
}
