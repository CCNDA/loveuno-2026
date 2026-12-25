<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Notifications\BirthdayGreeting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 會員生日祝福＋送 30 點（熊叔叔 2026-12-25 TG；Asana 1221833942119364）
class BirthdayGreetingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->setDate(2027, 3, 15)->setTime(8, 0));
        config(['loveuno.birthday.enabled' => true, 'loveuno.beta_readonly' => false]);
    }

    private function member(?int $m, ?int $d, array $user = []): User
    {
        $u = User::factory()->create($user);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'birth_month' => $m, 'birth_day' => $d]);

        return $u;
    }

    private function points(User $u): int
    {
        return (int) DB::table('users')->where('id', $u->id)->value('points');
    }

    private function run_(array $args = []): void
    {
        $this->artisan('members:birthday', $args)->assertSuccessful();
    }

    public function test_config_default_is_off_and_30_points(): void
    {
        $cfg = require base_path('config/loveuno.php');
        $this->assertFalse($cfg['birthday']['enabled']);
        $this->assertSame(30, $cfg['birthday']['points']);
    }

    public function test_off_does_nothing(): void
    {
        config(['loveuno.birthday.enabled' => false]);
        $u = $this->member(3, 15);

        $this->run_();

        $this->assertSame(0, $this->points($u));
        Notification::assertNothingSent();
    }

    public function test_birthday_today_gets_30_points_and_mail_once(): void
    {
        $u = $this->member(3, 15);
        $other = $this->member(3, 16);
        $unknown = $this->member(null, null);

        $this->run_();
        $this->run_(); // 同一天重跑：不再給、不再寄

        $this->assertSame(30, $this->points($u));
        $this->assertSame(0, $this->points($other));
        $this->assertSame(0, $this->points($unknown));
        $this->assertSame(1, DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'birthday')->where('ref', '2027')->count());
        Notification::assertSentToTimes($u, BirthdayGreeting::class, 1);
        Notification::assertNotSentTo($other, BirthdayGreeting::class);
        Notification::assertNotSentTo($unknown, BirthdayGreeting::class);
    }

    public function test_next_year_gives_again(): void
    {
        $u = $this->member(3, 15);
        $this->run_();
        $this->travelTo(now()->addYear());
        $this->run_();

        $this->assertSame(60, $this->points($u));
        Notification::assertSentToTimes($u, BirthdayGreeting::class, 2);
    }

    public function test_leap_day_birthday_on_feb_28_in_common_year_only(): void
    {
        $u = $this->member(2, 29);
        $this->travelTo(now()->setDate(2027, 2, 28));
        $this->run_();
        $this->assertSame(30, $this->points($u));

        // 閏年 2/28 不算（2/29 那天才算）
        $v = $this->member(2, 29);
        $this->travelTo(now()->setDate(2028, 2, 28));
        $this->run_();
        $this->assertSame(0, $this->points($v));
        $this->travelTo(now()->setDate(2028, 2, 29));
        $this->run_();
        $this->assertSame(30, $this->points($v));
    }

    public function test_skips_deleted_suspended_inactive_demo_unverified(): void
    {
        $ok = $this->member(3, 15);
        $deleted = $this->member(3, 15, ['deleted_at' => now()]);
        $suspended = $this->member(3, 15, ['suspended_at' => now()]);
        $inactive = $this->member(3, 15);
        $inactive->forceFill(['is_active' => false])->save();
        $demo = $this->member(3, 15, ['is_demo' => true]);
        $unverified = $this->member(3, 15, ['email_verified_at' => null]);

        $this->run_();

        $this->assertSame(30, $this->points($ok));
        foreach ([$deleted, $suspended, $inactive, $demo, $unverified] as $u) {
            $this->assertSame(0, $this->points($u), 'user ' . $u->id);
            Notification::assertNotSentTo($u, BirthdayGreeting::class);
        }
    }

    public function test_notify_email_off_still_gets_points_and_mail(): void
    {
        // 熊叔叔 12/25 TG 乙「生日信一律寄」：「Email 通知」關掉也寄
        $u = $this->member(3, 15);
        $u->forceFill(['notify_email' => false])->save();

        $this->run_();

        $this->assertSame(30, $this->points($u));
        Notification::assertSentToTimes($u, BirthdayGreeting::class, 1);
    }

    public function test_dry_run_changes_nothing_even_when_off(): void
    {
        config(['loveuno.birthday.enabled' => false]);
        $u = $this->member(3, 15);

        $this->artisan('members:birthday', ['--dry-run' => true])
            ->expectsOutputToContain('（試跑）今天生日：1 人')
            ->assertSuccessful();

        $this->assertSame(0, $this->points($u));
        Notification::assertNothingSent();
    }

    public function test_beta_readonly_does_nothing(): void
    {
        config(['loveuno.beta_readonly' => true]);
        $u = $this->member(3, 15);

        $this->run_();

        $this->assertSame(0, $this->points($u));
        Notification::assertNothingSent();
    }

    public function test_mail_content(): void
    {
        $u = $this->member(3, 15);
        $mail = (new BirthdayGreeting(30))->toMail($u);
        $text = implode("\n", array_merge([$mail->subject, $mail->greeting], $mail->introLines, $mail->outroLines));

        $this->assertStringContainsString('生日快樂', $mail->subject);
        $this->assertStringContainsString('30 點', $text);
        $this->assertStringContainsString($u->name, $mail->greeting);
        $this->assertSame(route('center.points'), $mail->actionUrl);
        $this->assertStringNotContainsString('1990', $text); // 不放出生年、年齡
        $this->assertStringNotContainsString('Email 通知', $text); // 一律寄，不提可以關掉
    }

    public function test_greeting_name_cannot_make_links_or_headings(): void
    {
        $u = $this->member(3, 15);
        $u->forceFill(['name' => "[領獎](https://evil.example)\n# 大標"])->save();
        $html = (string) (new BirthdayGreeting(30))->toMail($u->fresh())->render();

        $this->assertStringNotContainsString('href="https://evil.example"', $html);
        $this->assertSame(1, substr_count($html, '<h1')); // 只有招呼語本身
        $this->assertStringContainsString('領獎', $html);
    }

    public function test_scheduled_daily_at_8(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'members:birthday'));
        $this->assertCount(1, $events);
        $this->assertSame('0 8 * * *', $events->first()->expression);
    }
}
