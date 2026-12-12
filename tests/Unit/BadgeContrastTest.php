<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

// 小布 12/12 審 C1：只有圖示的鈕（日記齒輪、個人頁鉛筆、收件匣刪除），白線對淺褐 #E5BBA2 只有 1.76:1，WCAG 1.4.11 要 3:1。
// 熊叔叔 12/12 TG 甲「(2) 全部改深」→ 功能圖示圓底一律 #A86F55（4.14:1）
class BadgeContrastTest extends TestCase
{
    private static function lum(string $hex): float
    {
        $c = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
        $c = array_map(fn ($x) => $x <= 0.04045 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    public function test_badge_circle_has_3_to_1_against_white_strokes(): void
    {
        $dir = dirname(__DIR__, 2) . "/public/images/brand";
        $files = array_merge(glob("$dir/*-badge.svg"), ["$dir/pray.svg", "$dir/comment.svg"]);
        $files = array_filter($files, fn ($f) => ! str_ends_with($f, "verified-badge.svg"));
        $this->assertGreaterThanOrEqual(5, count($files));
        foreach ($files as $f) {
            $s = file_get_contents($f);
            $this->assertMatchesRegularExpression("/<circle[^>]*fill=\"(#[0-9A-Fa-f]{6})\"/", $s, basename($f));
            preg_match("/<circle[^>]*fill=\"(#[0-9A-Fa-f]{6})\"/", $s, $m);
            $ratio = (1.05) / (self::lum($m[1]) + 0.05);
            $this->assertGreaterThanOrEqual(3.0, $ratio, basename($f) . " 圓底 {$m[1]} 對白線只有 " . round($ratio, 2));
        }
    }
}
