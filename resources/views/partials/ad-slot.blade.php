{{-- 廣告位（300x250；熊叔叔 2026-11-05 定尺寸）。用法：@include('partials.ad-slot', ['unit' => 'LoveunoA'])
     2026-12-01 熊叔叔 TG「愛諾園新版的廣告板位要上」「放兩個 300x250」：接 Google Ad Manager（網路代碼與版位在 config loveuno.gam）。
     ・gam.enabled 開著：輸出 GPT 的版位容器，由 public/js/ads.js 定義並顯示（不寫行內 script）。
     ・沒開：第一個版位維持協會的奉獻支持（11/5「廣告位先放協會的圖」），其他版位不輸出。
     版位名稱只認 config 裡列的，不認得的不輸出。 --}}
@php
    $gam = (array) config('loveuno.gam');
    $units = array_values((array) ($gam['units'] ?? []));
    $unit = (string) ($unit ?? ($units[0] ?? ''));
    $known = in_array($unit, $units, true);
    $gamOn = ! empty($gam['enabled']) && $known && preg_match('/^\d+$/', (string) ($gam['network'] ?? '')) === 1;
    $isFirst = $known && $unit === $units[0];
@endphp
@if ($gamOn)
    <aside class="ad-slot ad-slot-{{ $isFirst ? 'a' : 'b' }}" aria-label="廣告">
        <p class="ad-label">廣告</p>
        <div id="div-gpt-ad-{{ $unit }}" class="ad-gpt" data-gpt-unit="/{{ $gam['network'] }}/{{ $unit }}"></div>
    </aside>
@elseif ($isFirst || ! $known && $unit === '')
    <aside class="ad-slot ad-slot-a" aria-label="廣告">
        <p class="ad-label">廣告</p>
        <a class="ad-box" href="{{ config('loveuno.links.devote') }}" rel="noopener">
            <img src="{{ asset('images/brand/logo.svg') }}" alt="" width="115" height="40">
            <strong>支持愛諾園</strong>
            <span>您的奉獻讓基督徒單身朋友<br>有一個安心認識彼此的地方</span>
            <span class="ad-cta">奉獻支持 →</span>
        </a>
    </aside>
@endif
