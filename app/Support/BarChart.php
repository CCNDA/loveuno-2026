<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

// 橫條圖（現況統計用；熊叔叔 2026-12-20 TG「搭配圖表呈現」；Asana 1221684498503589）。
// 伺服器端直接用 HTML／CSS 畫，不載入圖表套件；不用 SVG viewBox，手機上字才不會跟著縮小。
// 做法照 dataviz 準則：細條、數值端 4px 圓角貼著基線、同組兩條之間留 2px、數值直接標在條尾（文字用文字色，不用系列色）、
// 兩個系列以上才有圖例、每條有滑鼠提示（title）、看不到顏色的人看下面的表格（圖是表格的輔助，不取代表格）。
// 前台被遮的格子（少於 10）傳 v = null：不畫條、只寫字，避免用條長反推出數字。
class BarChart
{
    // 弟兄藍、姊妹赭紅：dataviz validate_palette 白底檢查全過（CVD ΔE 26.7、對比都 ≥ 3:1）
    public const MEN = '#257de0';

    public const WOMEN = '#b5452f';

    public const ONE = '#a46246';   // 單一系列：網站主按鈕的褐色（白底 4.76:1）

    /**
     * @param  list<string>  $categories  類別（每一組）
     * @param  list<array{name:string,color:string,values:list<array{v:int|float|null,text:string}>}>  $series
     */
    public static function html(string $title, array $categories, array $series, ?float $max = null): HtmlString
    {
        $shown = [];
        foreach ($series as $s) {
            foreach ($s['values'] as $c) {
                if ($c['v'] !== null) {
                    $shown[] = (float) $c['v'];
                }
            }
        }
        $max = $max ?? max([1.0, ...$shown]);
        $multi = count($series) > 1;

        $out = '<div class="hbar" role="img" aria-label="' . e($title . '（確切數字見下方表格）') . '">';
        if ($multi) {
            $out .= '<ul class="chart-legend">';
            foreach ($series as $s) {
                $out .= '<li><span class="chart-swatch" style="background:' . e($s['color']) . '"></span>' . e($s['name']) . '</li>';
            }
            $out .= '</ul>';
        }
        foreach ($categories as $i => $cat) {
            $out .= '<div class="hbar-group"><div class="hbar-cat">' . e($cat) . '</div><div class="hbar-bars">';
            foreach ($series as $s) {
                $c = $s['values'][$i] ?? ['v' => null, 'text' => ''];
                $p = $c['v'] === null ? 0 : round(max(0.0, min(1.0, (float) $c['v'] / $max)), 4);
                $tip = $cat . ($multi ? ' ' . $s['name'] : '') . '：' . $c['text'];
                $out .= '<div class="hbar-row" title="' . e($tip) . '">';
                if ($p > 0) {
                    $out .= '<span class="hbar-bar" style="--p:' . $p . ';background:' . e($s['color']) . '"></span>';
                }
                $out .= '<span class="hbar-val">' . e($c['text']) . '</span></div>';
            }
            $out .= '</div></div>';
        }
        $out .= '</div>';

        return new HtmlString($out);
    }

    /** 把前台顯示字（可能是「少於 10」）轉成圖要的格子：被遮的不給長度 */
    public static function cell(int|float|null $v, string $text): array
    {
        return ['v' => str_starts_with($text, '少於') || $text === '—' ? null : $v, 'text' => $text];
    }
}
