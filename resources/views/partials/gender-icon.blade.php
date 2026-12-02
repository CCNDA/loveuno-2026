{{-- 性別圖示（自己畫的 SVG；文字符號 ♂♀ 在 iPhone 會變小、往下掉。熊叔叔 2026-12-02）。
     用法：@include('partials.gender-icon', ['gender' => $profile?->gender, 'label' => true])
     label=true：旁邊沒有寫「弟兄／姊妹」的地方（心情日記牆暱稱旁），給螢幕閱讀器一個看不見的字；
     旁邊已經有字的地方（認識朋友卡片）不用帶 label，圖示就只是裝飾。沒填性別就什麼都不出。 --}}
@if (in_array($gender ?? null, ['男', '女'], true))<svg class="gender-icon gender-{{ $gender === '男' ? 'm' : 'f' }}" viewBox="0 0 24 24" aria-hidden="true" focusable="false">@if ($gender === '男')<circle cx="10" cy="14" r="5.5"/><path d="M14 10l6-6M15 4h5v5"/>@else<circle cx="12" cy="9" r="5.5"/><path d="M12 14.5V22M8.5 18.5h7"/>@endif</svg>@if ($label ?? false)<span class="visually-hidden">（{{ $gender === '男' ? '弟兄' : '姊妹' }}）</span>@endif
@endif
