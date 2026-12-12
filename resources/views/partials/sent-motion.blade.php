{{-- 送出後的小動態（Asana 1221053539718695；熊叔叔 12/1「送禮物／傳紙條送出後要有動態效果」）。
     圖自己畫、顏色走 app.css 變數（.sm-* 樣式）；只是裝飾，aria-hidden，報讀照常念通知文字。
     動畫在 app.css「送出後的小動態」：≤0.9 秒、不擋操作；減少動態效果時不動（圖照樣在）。 --}}
@if ($kind === 'gift')
<span class="sent-motion sent-motion-gift" data-sent-motion="gift" aria-hidden="true"><svg viewBox="0 0 44 44" width="44" height="44" focusable="false">
    <g class="sm-box">
        <rect class="sm-fill" x="8" y="20" width="28" height="19" rx="2.5"/>
        <rect class="sm-ribbon" x="19.5" y="20" width="5" height="19"/>
    </g>
    <g class="sm-lid">
        <rect class="sm-fill" x="5.5" y="14" width="33" height="7" rx="2.5"/>
        <rect class="sm-ribbon" x="19.5" y="14" width="5" height="7"/>
        <path class="sm-bow" d="M22 14c-3.5-5.5-9.5-6-9.5-2.4 0 2.4 4.6 2.4 9.5 2.4zM22 14c3.5-5.5 9.5-6 9.5-2.4 0 2.4-4.6 2.4-9.5 2.4z"/>
    </g>
    <path class="sm-spark sm-spark-1" d="M8 6l1.2 2.8L12 10l-2.8 1.2L8 14l-1.2-2.8L4 10l2.8-1.2z"/>
    <path class="sm-spark sm-spark-2" d="M36 3l1 2.2 2.2.8-2.2.8-1 2.2-.8-2.2L33 6l2.2-.8z"/>
    <path class="sm-spark sm-spark-3" d="M40 16l.8 1.7 1.7.8-1.7.8-.8 1.7-.8-1.7-1.7-.8 1.7-.8z"/>
</svg></span>
@elseif ($kind === 'note')
<span class="sent-motion sent-motion-note" data-sent-motion="note" aria-hidden="true"><svg viewBox="0 0 32 32" width="32" height="32" focusable="false">
    <circle class="sm-seal" cx="16" cy="16" r="13"/>
    <circle class="sm-seal-ring" cx="16" cy="16" r="9.5"/>
    <path class="sm-heart" d="M16 21.5c-3.2-2.4-5.2-4.1-5.2-6.1 0-1.4 1-2.4 2.4-2.4 1.1 0 2 .6 2.8 1.6.8-1 1.7-1.6 2.8-1.6 1.4 0 2.4 1 2.4 2.4 0 2-2 3.7-5.2 6.1z"/>
</svg></span>
@endif
