<?php

namespace App\Console\Commands;

use App\Models\PushSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// 開推播人數：php artisan push:stats [--since=YYYY-MM-DD] [--json]
// PWA 第一階段第 ④ 項（Asana 1221363941898142）：推播開通起一個月（約 1/18）交數字。
// 數的是「現在還有訂閱的人」：會員關掉推播或登出，那台裝置的訂閱會被刪（PushController），所以這是當下人數、不是累計。
// 只印數字，不印帳號、email、推播網址。
class PushStats extends Command
{
    protected $signature = 'push:stats {--since= : 只另外數這天（含）之後新開的，格式 YYYY-MM-DD} {--json : 輸出 JSON}';

    protected $description = '開推播人數：會員數、裝置數、平台分布（iPhone／Android／電腦）';

    public function handle(): int
    {
        $since = $this->option('since');
        if ($since !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $since)) {
            $this->error('--since 要寫成 YYYY-MM-DD，例如 2026-12-19。');

            return self::FAILURE;
        }

        $platforms = ['ios' => 0, 'android' => 0, 'desktop' => 0, 'other' => 0];
        foreach (PushSubscription::query()->pluck('user_agent') as $ua) {
            $platforms[self::platform((string) $ua)]++;
        }
        $out = [
            'members' => PushSubscription::query()->distinct()->count('user_id'),
            'devices' => PushSubscription::query()->count(),
            'platforms' => $platforms,
        ];
        if ($since !== null) {
            $from = Carbon::parse($since)->startOfDay();
            $out['since'] = $since;
            $out['new_members_since'] = PushSubscription::query()->where('created_at', '>=', $from)->distinct()->count('user_id');
            $out['new_devices_since'] = PushSubscription::query()->where('created_at', '>=', $from)->count();
        }

        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $this->line(sprintf('開推播的會員：%d 人（裝置：%d 台）', $out['members'], $out['devices']));
        $this->line(sprintf('平台：iPhone／iPad %d、Android %d、電腦 %d、其他 %d', $platforms['ios'], $platforms['android'], $platforms['desktop'], $platforms['other']));
        if ($since !== null) {
            $this->line(sprintf('%s 起新開：%d 人（%d 台）', $since, $out['new_members_since'], $out['new_devices_since']));
        }
        $this->line('（現在還開著的才算；關掉推播或登出的裝置不算在內）');

        return self::SUCCESS;
    }

    // iPadOS 13 起 Safari 預設送桌機 UA（Macintosh），會算進「電腦」。
    public static function platform(string $ua): string
    {
        if (preg_match('/iPhone|iPad|iPod/i', $ua)) {
            return 'ios';
        }
        if (preg_match('/Android/i', $ua)) {
            return 'android';
        }
        if (preg_match('/Windows|Macintosh|X11|Linux|CrOS/i', $ua)) {
            return 'desktop';
        }

        return 'other';
    }
}
