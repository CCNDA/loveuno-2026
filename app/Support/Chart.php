<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

// 現況統計的圖表（熊叔叔 2026-12-20 TG「搭配圖表呈現」「多一些圖表種類吧」；Asana 1221684498503589）。
// 伺服器端用 HTML／CSS 畫（折線的線用一小段 SVG），不載入圖表套件；字都是 HTML，手機上不會跟著縮小。
// 照 dataviz 準則挑形式：大數字（單一重點）、圓餅（一個整體分幾份）、直條（少數幾個量）、
// 人口金字塔（男女年齡）、橫條（類別多、名稱長）、折線（隨時間變化）、量表列（好幾個比例）。
// 共同規則：數值直接標在圖上（文字用文字色，不用系列色）、兩個系列以上才有圖例、每個記號有滑鼠提示（title）、
// 圖是 role="img"＋標題，確切數字看下面的表格。前台被遮的格子（少於 10）傳 v = null：不畫長度、只寫字。
class Chart
{
    // 顏色都用 dataviz validate_palette 白底跑過。弟兄藍／姊妹赭紅全頁固定，別的圖不用這兩色。
    public const MEN = '#257de0';

    public const WOMEN = '#b5452f';

    public const ONE = '#a46246';      // 單一系列：網站主按鈕褐（白底 4.76:1）

    public const VIOLET = '#6a4ce2';

    public const ORANGE = '#f47230';   // 白底 2.88:1：只用在旁邊有數字標籤、下面有表格的圖

    public const AQUA = '#00b894';     // 白底 2.54:1：同上

    public const GRAY = '#9a8f88';     // 「沒填」／合併的幾項：中性灰，不佔類別色

    public const GRAY_LIGHT = '#cfc5be';   // 其他沒預期到的類別：淺灰，跟「沒填」分得出來

    /**
     * 前台顯示字轉成圖要的格子：被遮的（少於 10／不公開／—）不給長度；
     * 其他的長度、角度都照「顯示出來的字」算（取過整數的那個），不用原始數字——
     * 不然條長、圓餅角度會洩漏沒寫出來的確切數（小鹿 12/20 跨模型審查）。$v 只當備用（字不是數字時）。
     */
    public static function cell(int|float|null $v, string $text): array
    {
        if (\App\Services\SiteStats::hidden($text)) {
            return ['v' => null, 'text' => $text];
        }
        $num = str_replace([',', '%'], '', $text);

        return ['v' => is_numeric($num) ? (float) $num : $v, 'text' => $text];
    }

    private static function open(string $class, string $title): string
    {
        return '<div class="' . $class . '" role="img" aria-label="' . e($title . '（確切數字見下方表格）') . '">';
    }

    /** @param list<array{name:string,color:string}> $series */
    private static function legend(array $series): string
    {
        $out = '<ul class="chart-legend">';
        foreach ($series as $s) {
            $out .= '<li><span class="chart-swatch" style="background:' . e($s['color']) . '"></span>' . e($s['name']) . '</li>';
        }

        return $out . '</ul>';
    }

    private static function ratio(int|float|null $v, float $max): float
    {
        return $v === null || $max <= 0 ? 0.0 : round(max(0.0, min(1.0, (float) $v / $max)), 4);
    }

    private static function maxOf(array $cells): float
    {
        return max([1.0, ...array_map(fn ($c) => (float) $c['v'], array_filter($cells, fn ($c) => $c['v'] !== null))]);
    }

    /** 大數字：一排幾個重點數字 @param list<array{label:string,text:string}> $tiles */
    public static function tiles(array $tiles): HtmlString
    {
        $out = '<ul class="stat-tiles">';
        foreach ($tiles as $t) {
            // 數字會從 0 數上來（js/chart-motion.js），讀屏讀旁邊不動的那一份（小布 12/20）
            $out .= '<li class="stat-tile"><span class="stat-num" aria-hidden="true">' . e($t['text']) . '</span><span class="visually-hidden">' . e($t['text']) . '</span><span class="stat-label">' . e($t['label']) . '</span></li>';
        }

        return new HtmlString($out . '</ul>');
    }

    /** 橫條（可分組）@param list<array{name:string,color:string,values:list<array{v:int|float|null,text:string}>}> $series */
    public static function bars(string $title, array $categories, array $series, ?float $max = null): HtmlString
    {
        $max = $max ?? self::maxOf(array_merge(...array_column($series, 'values')));
        $multi = count($series) > 1;
        $out = self::open('hbar', $title) . ($multi ? self::legend($series) : '');
        foreach ($categories as $i => $cat) {
            $out .= '<div class="hbar-group"><div class="hbar-cat">' . e($cat) . '</div><div class="hbar-bars">';
            foreach ($series as $s) {
                $c = $s['values'][$i] ?? ['v' => null, 'text' => ''];
                $p = self::ratio($c['v'], $max);
                $out .= '<div class="hbar-row" title="' . e($cat . ($multi ? ' ' . $s['name'] : '') . '：' . $c['text']) . '">';
                if ($p > 0) {
                    $out .= '<span class="hbar-bar" style="--p:' . $p . ';background:' . e($s['color']) . '"></span>';
                }
                $out .= '<span class="hbar-val">' . e($c['text']) . '</span></div>';
            }
            $out .= '</div></div>';
        }

        return new HtmlString($out . '</div>');
    }

    /** 直條：少數幾個量（最近登入）@param list<array{v:int|float|null,text:string}> $values */
    public static function columns(string $title, array $categories, array $values, string $color): HtmlString
    {
        $max = self::maxOf($values);
        $out = self::open('vbar', $title) . '<div class="vbar-plot">';
        foreach ($categories as $i => $cat) {
            $c = $values[$i] ?? ['v' => null, 'text' => ''];
            $p = self::ratio($c['v'], $max);
            $out .= '<div class="vbar-col" title="' . e($cat . '：' . $c['text']) . '"><span class="vbar-val">' . e($c['text']) . '</span>';
            $out .= $p > 0 ? '<span class="vbar-bar" style="--p:' . $p . ';background:' . e($color) . '"></span>' : '<span class="vbar-bar vbar-none"></span>';
            $out .= '<span class="vbar-cat">' . e($cat) . '</span></div>';
        }

        return new HtmlString($out . '</div></div>');
    }

    /** 人口金字塔：左邊弟兄、右邊姊妹，同一個比例尺 */
    public static function pyramid(string $title, array $categories, array $left, array $right): HtmlString
    {
        $max = self::maxOf(array_merge($left['values'], $right['values']));
        $out = self::open('pyr', $title) . self::legend([$left, $right]);
        foreach ($categories as $i => $cat) {
            $out .= '<div class="pyr-row">';
            foreach (['l' => $left, 'r' => $right] as $side => $s) {
                $c = $s['values'][$i] ?? ['v' => null, 'text' => ''];
                $p = self::ratio($c['v'], $max);
                $out .= '<div class="pyr-side pyr-' . $side . '" title="' . e($cat . ' ' . $s['name'] . '：' . $c['text']) . '">';
                $bar = $p > 0 ? '<span class="pyr-bar" style="--p:' . $p . ';background:' . e($s['color']) . '"></span>' : '';
                $val = '<span class="pyr-val">' . e($c['text']) . '</span>';
                $out .= $side === 'l' ? $val . $bar : $bar . $val;
                $out .= '</div>';
                if ($side === 'l') {
                    $out .= '<div class="pyr-cat">' . e($cat) . '</div>';
                }
            }
            $out .= '</div>';
        }

        return new HtmlString($out . '</div>');
    }

    /**
     * 圓餅圖：一個整體分幾份（男女比例、婚姻；熊叔叔 12/20「有些應該要用圓餅圖 例如男女比」）。
     * 用 CSS conic-gradient 畫，每份之間留 1 度白縫；份數、人數、百分比寫在旁邊的圖例，不靠顏色辨認。
     *
     * @param  list<array{name:string,color:string,v:int|float|null,text:string}>  $parts
     */
    public static function pie(string $title, array $parts): HtmlString
    {
        $total = array_sum(array_map(fn ($p) => (float) ($p['v'] ?? 0), $parts));
        $drawn = array_values(array_filter($parts, fn ($p) => ($p['v'] ?? 0) > 0));
        $stops = [];
        $at = 0.0;
        foreach ($drawn as $p) {
            $end = $at + 360 * (float) $p['v'] / max(1.0, $total);
            $gap = count($drawn) > 1 ? min(1.0, ($end - $at) / 2) : 0.0;
            if ($gap > 0) {
                $stops[] = 'var(--surface) ' . round($at, 2) . 'deg ' . round($at + $gap, 2) . 'deg';
            }
            $stops[] = $p['color'] . ' ' . round($at + $gap, 2) . 'deg ' . round($end, 2) . 'deg';
            $at = $end;
        }
        $tip = implode('、', array_map(fn ($p) => $p['name'] . ' ' . $p['text'], $parts));
        $out = self::open('pie', $title);
        $out .= '<div class="pie-disc" title="' . e($tip) . '" style="background:conic-gradient(' . e(implode(', ', $stops ?: ['var(--line) 0deg 360deg'])) . ')"></div>';
        $out .= '<ul class="chart-legend pie-legend">';
        foreach ($parts as $p) {
            $pct = ($p['v'] ?? null) !== null && $total > 0 ? '（' . round(100 * (float) $p['v'] / $total) . '%）' : '';
            $out .= '<li><span class="chart-swatch" style="background:' . e($p['color']) . '"></span>' . e($p['name']) . ' <b>' . e($p['text']) . '</b>' . e($pct) . '</li>';
        }

        return new HtmlString($out . '</ul></div>');
    }

    /**
     * 折線：隨時間變化（每年禮物、紙條）。一條 y 軸、從 0 開始；線用 SVG（拉伸不影響線寬），點和字用 HTML。
     *
     * @param  list<array{name:string,color:string,values:list<array{v:int|float|null,text:string}>}>  $series
     */
    public static function line(string $title, array $xLabels, array $series): HtmlString
    {
        $max = self::maxOf(array_merge(...array_column($series, 'values')));
        $n = count($xLabels);
        $x = fn ($i) => $n > 1 ? round(8 + 84 * $i / ($n - 1), 2) : 50.0;   // 左右留 8%：第一個年份和點不會被切掉
        $y = fn ($v) => round(100 - 90 * (float) $v / $max, 2);   // 上面留 10% 放數字
        $out = self::open('lchart', $title) . (count($series) > 1 ? self::legend($series) : '') . '<div class="lchart-plot">';
        $out .= '<svg class="lchart-svg" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">';
        $out .= '<line x1="0" x2="100" y1="100" y2="100" class="lchart-base" vector-effect="non-scaling-stroke"/>';
        foreach ($series as $si => $s) {
            $dash = $si > 0 ? ' stroke-dasharray="6 4"' : '';   // 第二條起虛線：高對比模式下線都同色也分得出來（小布 12/20）
            $pts = [];
            foreach ($s['values'] as $i => $c) {
                if ($c['v'] === null) {   // 被遮的年份：線斷開
                    if (count($pts) > 1) {
                        $out .= '<polyline fill="none" stroke="' . e($s['color']) . '"' . $dash . ' points="' . implode(' ', $pts) . '" vector-effect="non-scaling-stroke"/>';
                    }
                    $pts = [];

                    continue;
                }
                $pts[] = $x($i) . ',' . $y($c['v']);
            }
            if (count($pts) > 1) {
                $out .= '<polyline fill="none" stroke="' . e($s['color']) . '"' . $dash . ' points="' . implode(' ', $pts) . '" vector-effect="non-scaling-stroke"/>';
            }
        }
        $out .= '</svg>';
        foreach ($series as $s) {
            $last = array_key_last(array_filter($s['values'], fn ($c) => $c['v'] !== null));
            foreach ($s['values'] as $i => $c) {
                if ($c['v'] === null) {
                    continue;
                }
                $out .= '<span class="lchart-dot" style="left:' . $x($i) . '%;top:' . $y($c['v']) . '%;background:' . e($s['color']) . '" title="' . e($xLabels[$i] . ' ' . $s['name'] . '：' . $c['text']) . '"></span>';
                if ($i === $last) {   // 只標最後一點（不在每一點都寫數字）
                    $out .= '<span class="lchart-lab" style="left:' . $x($i) . '%;top:' . $y($c['v']) . '%">' . e($c['text']) . '</span>';
                }
            }
        }
        $out .= '</div><div class="lchart-x">';
        foreach ($xLabels as $i => $l) {
            $out .= '<span style="left:' . $x($i) . '%">' . e($l) . '</span>';
        }

        return new HtmlString($out . '</div></div>');
    }

    /** 量表列：好幾個比例，每列一個名稱、一條 0～100% 的軌道、一個數字 @param list<array{label:string,color:string,v:float|null,text:string}> $rows */
    public static function meters(string $title, array $rows): HtmlString
    {
        $out = self::open('meters', $title);
        foreach ($rows as $r) {
            $p = self::ratio($r['v'], 100);
            $out .= '<div class="meter-row" title="' . e($r['label'] . '：' . $r['text']) . '"><span class="meter-label">' . e($r['label']) . '</span>';
            $out .= '<span class="meter-track"><span class="meter-fill" style="--p:' . $p . ';background:' . e($r['color']) . '"></span></span>';
            $out .= '<span class="meter-val">' . e($r['text']) . '</span></div>';
        }

        return new HtmlString($out . '</div>');
    }
}
