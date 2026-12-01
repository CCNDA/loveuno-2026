{{-- 廣告位（設計稿首頁右欄；熊叔叔 2026-11-05 TG：用協會網站首頁的尺寸「300x250 的」）。
     2026-12-01 熊叔叔 TG「換成真的廣告圖」：config loveuno.ad 有 image＋link 就放廣告圖；
     沒設定就維持協會自己的奉獻支持（11/5「廣告位先放協會的圖」）。換廣告只要換圖檔和設定，公測站記得 config:cache。 --}}
@php
    $ad = (array) config('loveuno.ad');
    $adImage = trim((string) ($ad['image'] ?? ''));
    $adLink = trim((string) ($ad['link'] ?? ''));
    $adOn = $adImage !== '' && preg_match('#^https://#', $adLink) === 1;
@endphp
<aside class="ad-slot" aria-label="廣告">
    <p class="ad-label">廣告</p>
    @if ($adOn)
        <a class="ad-img" href="{{ $adLink }}" target="_blank" rel="noopener sponsored">
            <img src="{{ asset($adImage) }}" @if (! empty($ad['image_2x'])) srcset="{{ asset($adImage) }} 1x, {{ asset($ad['image_2x']) }} 2x" @endif
                 alt="{{ $ad['alt'] ?? '' }}" width="300" height="250" loading="lazy">
        </a>
    @else
        <a class="ad-box" href="{{ config('loveuno.links.devote') }}" rel="noopener">
            <img src="{{ asset('images/brand/logo.svg') }}" alt="" width="115" height="40">
            <strong>支持愛諾園</strong>
            <span>您的奉獻讓基督徒單身朋友<br>有一個安心認識彼此的地方</span>
            <span class="ad-cta">奉獻支持 →</span>
        </a>
    @endif
</aside>
