{{-- 日記牆每 10 篇插一格廣告（熊叔叔 2026-12-07 TG「日記動態牆應該每十筆有一次廣告圖 手機版」「一個，電腦版兩個橫排」）。
     熊叔叔 12/7 再補：「電腦版只要右側，動態牆不要有」→ 只有單欄版面（64rem 以下）顯示，電腦版兩欄時 CSS 藏起來，
     js/ads.js 不會替看不到的格子要廣告。一格只放一個（第一個版位）。
     $n＝第幾格（第 10 篇後面是 1、第 20 篇後面是 2…），div id 用它，往下拉接下一批也不會重複。
     廣告開關沒開就什麼都不輸出（不重複放奉獻支持那格）。 --}}
@php
    $gam = (array) config('loveuno.gam');
    $units = array_values((array) ($gam['units'] ?? []));
    $feedOn = ! empty($gam['enabled']) && count($units) >= 1 && preg_match('/^\d+$/', (string) ($gam['network'] ?? '')) === 1;
    $n = (int) $n;
@endphp
@if ($feedOn && $n > 0)
            <li class="wall-ad">
                <aside aria-label="廣告">
                    <p class="ad-label">廣告</p>
                    <div id="div-gpt-ad-feed{{ $n }}" class="ad-gpt" data-gpt-unit="/{{ $gam['network'] }}/{{ $units[0] }}"></div>
                </aside>
            </li>
@endif
