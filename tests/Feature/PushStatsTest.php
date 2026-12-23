<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

// PWA 第一階段第 ④ 項：開推播人數計數（Asana 1221363941898142）。
class PushStatsTest extends TestCase
{
    use RefreshDatabase;

    private function sub(User $u, string $ua, string $created = '2026-12-10 10:00:00'): void
    {
        $ep = 'https://fcm.googleapis.com/fcm/send/'.uniqid('', true);
        $s = new PushSubscription;
        $s->forceFill([
            'user_id' => $u->id, 'endpoint' => $ep, 'endpoint_hash' => hash('sha256', $ep),
            'p256dh' => 'p', 'auth' => 'a', 'user_agent' => $ua,
        ]);
        $s->created_at = Carbon::parse($created);
        $s->save();
    }

    public function test_counts_members_devices_platforms_and_since(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15';
        $android = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120 Mobile';
        $pc = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120';
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $this->sub($a, $iphone, '2026-12-01 09:00:00');
        $this->sub($a, $pc, '2026-12-20 09:00:00');      // 同一人兩台：人數只算一次
        $this->sub($b, $android, '2026-12-20 09:00:00');
        $this->sub($c, '', '2026-12-25 09:00:00');         // 沒有 UA → 其他

        $this->assertSame(0, Artisan::call('push:stats', ['--since' => '2026-12-19', '--json' => true]));
        $out = json_decode(trim(Artisan::output()), true);
        $this->assertSame(3, $out['members']);
        $this->assertSame(4, $out['devices']);
        $this->assertSame(['ios' => 1, 'android' => 1, 'desktop' => 1, 'other' => 1], $out['platforms']);
        $this->assertSame('2026-12-19', $out['since']);
        $this->assertSame(3, $out['new_members_since']);   // a 12/20 新開一台也算這段期間有開
        $this->assertSame(3, $out['new_devices_since']);
    }

    public function test_plain_output_has_no_personal_data(): void
    {
        $u = User::factory()->create(['email' => 'someone@example.com']);
        $this->sub($u, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X)');

        $this->assertSame(0, Artisan::call('push:stats'));
        $text = Artisan::output();
        $this->assertStringContainsString('開推播的會員：1 人', $text);
        $this->assertStringContainsString('裝置：1 台', $text);
        $this->assertStringNotContainsString('someone@example.com', $text);
        $this->assertStringNotContainsString('fcm.googleapis.com', $text);
    }

    public function test_bad_since_date_fails(): void
    {
        $this->assertSame(1, Artisan::call('push:stats', ['--since' => '12/19']));
    }
}
