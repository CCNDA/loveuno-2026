{{-- 會員檔案分組小圖示（熊叔叔 2026-12-19 選「乙＋合一頁」：個人資料分三小組，每組一個圖示＋速覽膠囊＋經句框；票 1221054502905594）。
     自己畫的線條圖示，不用外部圖示庫：24×24 圓底 #A86F55＋白線 1.5、圓角端點，跟 images/brand/*-badge.svg 同一款。
     純裝飾：旁邊一定有文字標題，所以 aria-hidden，螢幕閱讀器不念。data-icon 給測試對「哪一組配哪個圖示」。 --}}
<svg class="pi-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false" data-icon="{{ $name }}"><circle class="pi-icon-bg" cx="12" cy="12" r="12"/><g fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">@switch($name)
    @case('basic')<circle cx="12" cy="9.3" r="2.5"/><path d="M7.5 17.5c0-2.6 2-4.6 4.5-4.6s4.5 2 4.5 4.6"/>@break
    @case('faith')<path d="M12 5.8v2.8M10.9 6.9h2.2M7.5 12.8 12 9.4l4.5 3.4M8.5 12v5.7h7V12M11 17.7v-2.2a1 1 0 0 1 2 0v2.2"/>@break
    @case('life')<path d="M7 12.2 12 7.8l5 4.4M8.3 11.1v6.4h7.4v-6.4"/><path d="M12 16c-1.2-.9-1.9-1.5-1.9-2.2a.95.95 0 0 1 1.9-.3.95.95 0 0 1 1.9.3c0 .7-.7 1.3-1.9 2.2z"/>@break
    @case('verse')<path d="M12 8.4c-1.4-1-3.1-1.4-5-1.4v9c1.9 0 3.6.4 5 1.4 1.4-1 3.1-1.4 5-1.4V7c-1.9 0-3.6.4-5 1.4zM12 8.4v9"/>@break
    @default<circle cx="12" cy="12" r="1.6"/>
@endswitch</g></svg>
