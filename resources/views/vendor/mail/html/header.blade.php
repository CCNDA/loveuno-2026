@props(['url'])
{{-- 愛諾園通知信頁首：蜜桃色底＋標誌（熊叔叔 2026-12-01）。信箱軟體多半不顯示 SVG，所以用 PNG；圖被擋時顯示 alt 的「愛諾園」。 --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/images/brand/mail-logo.png" class="logo" alt="愛諾園" width="127" height="44" style="color:#5a3a2e; font-size:18px; font-weight:bold;">
</a>
</td>
</tr>
