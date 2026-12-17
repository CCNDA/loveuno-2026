{{-- 會員頁按鈕小圖示（Figma Profile 142:22363「傳情書」信封、「約會」愛心；熊叔叔 12/2「icon 自己畫」，小芯自畫）。
     用 currentColor，跟按鈕字同色。用法：@include('members.partials.pill-icon', ['name' => 'note'|'date']) --}}
@if (($name ?? '') === 'note')
<svg class="pill-icon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 10.5 12 4l9 6.5V20a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 17.6s-3.6-2.2-3.6-4.5a1.9 1.9 0 0 1 3.6-.9 1.9 1.9 0 0 1 3.6.9c0 2.3-3.6 4.5-3.6 4.5z" fill="currentColor"/></svg>
@elseif (($name ?? '') === 'date')
<svg class="pill-icon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 20.6s-8-4.8-8-10.4A4.4 4.4 0 0 1 12 7.7a4.4 4.4 0 0 1 8 2.5c0 5.6-8 10.4-8 10.4z" fill="currentColor"/></svg>
@endif
