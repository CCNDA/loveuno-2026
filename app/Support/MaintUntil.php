<?php

namespace App\Support;

use Carbon\CarbonImmutable;

// 維護頁（errors/503）的「預計開放時間」（Asana 1221801241608096；1/1 切換手冊 T-0-3 artisan down 之前設 .env 再 config:cache）
// 設定 LOVEUNO_MAINT_UNTIL：ISO 8601、一定要帶時區（例 2027-01-01T15:00:00+08:00 或 ...Z），顯示時換成台北時間。
// 沒設、格式不對、沒帶時區、已經過了 → 回 null，頁面就不顯示（寧可不寫也不要寫錯的時間）
class MaintUntil
{
    private const ISO = '/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/';

    private const WEEK = ['日', '一', '二', '三', '四', '五', '六'];

    public static function at(?string $raw = null, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $raw = $raw ?? config('loveuno.maint_until');
        if (! is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '' || ! preg_match(self::ISO, $raw)) {
            return null;
        }
        try {
            $t = CarbonImmutable::parse($raw)->setTimezone('Asia/Taipei');
        } catch (\Throwable) {
            return null;
        }
        // 2027-02-30 這種 PHP 會自己進位成 3/2：跟原字串的日期對不上就當格式不對
        $orig = CarbonImmutable::parse($raw);
        if ($orig->format('Y-m-d') !== substr($raw, 0, 10)) {
            return null;
        }
        $now = $now ?? CarbonImmutable::now();
        if ($t->lessThanOrEqualTo($now)) {
            return null;
        }

        return $t;
    }

    // 「1 月 1 日（週五）15:00」；不顯示時回 null
    public static function label(?string $raw = null, ?CarbonImmutable $now = null): ?string
    {
        $t = self::at($raw, $now);

        return $t === null ? null : self::format($t);
    }

    public static function format(CarbonImmutable $t): string
    {
        $t = $t->setTimezone('Asia/Taipei');

        return $t->format('n').' 月 '.$t->format('j').' 日（週'.self::WEEK[(int) $t->format('w')].'）'.$t->format('H:i');
    }
}
