{{-- 首頁牆、個人頁日記牆：每篇日記下的單行快速留言共用這一個表情面板（熊叔叔 12/23 TG「甲 兩個都要加」）。
     按某篇的表情鈕（diaries/partials/wall-comments 的 [data-emoji-target]）時，js/emoji-picker.js 把這個面板搬到那篇的留言表單下面，插入到那個框。 --}}
<div class="emoji-shared" data-emoji-shared>
    @include('partials.emoji-panel', ['pid' => 'emoji-shared'])
</div>
