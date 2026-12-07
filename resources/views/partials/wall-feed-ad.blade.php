{{-- 日記牆每 10 篇插一格廣告（熊叔叔 2026-12-07 TG「日記動態牆應該每十筆有一次廣告圖 手機版」「一個，電腦版兩個橫排」）。
     手機只出第一個（第二個 CSS 藏起來、js/ads.js 不會替看不到的格子要廣告）；48rem 以上兩個並排。
     $n＝第幾格（第 10 篇後面是 1、第 20 篇後面是 2…），div id 用它，往下拉接下一批也不會重複。
     廣告開關沒開就什麼都不輸出（不重複放奉獻支持那格）。 --}}
@php
    $gam = (array) config('loveuno.gam');
    $units = array_values((array) ($gam['units'] ?? []));
    $feedOn = ! empty($gam['enabled']) && count($units) >= 2 && preg_match('/^\d+$/', (string) ($gam['network'] ?? '')) === 1;
    $n = (int) $n;
@endphp
@if ($feedOn && $n > 0)
            <li class="wall-ad">
                <aside aria-label="廣告">
                    <p class="ad-label">廣告</p>
                    <div class="wall-ad-pair">
                        <div id="div-gpt-ad-feed{{ $n }}-a" class="ad-gpt" data-gpt-unit="/{{ $gam['network'] }}/{{ $units[0] }}"></div>
                        <div id="div-gpt-ad-feed{{ $n }}-b" class="ad-gpt wall-ad-wide" data-gpt-unit="/{{ $gam['network'] }}/{{ $units[1] }}"></div>
                    </div>
                </aside>
            </li>
@endif
