{{-- 愛諾園表情：輸入框裡直接看到圖＋表情面板。紙條、日記本文、日記內頁留言共用（首頁牆快速留言用 partials/emoji-panel-shared）（熊叔叔 12/19 先做紙條；12/23 TG「甲 表情也加到日記和留言」「乙 要直接在框裡看到圖」）。
     用法：@include('partials.emoji-picker', ['for' => 'body'])，for＝原本的 textarea id。
     有 JS：js/emoji-picker.js 在 textarea 前面放一個可編輯框（表情顯示成圖），textarea 藏起來，送出時把框裡的內容換回代碼 [lu:char-amen] 寫回 textarea。
     沒 JS：照舊用 textarea（按鈕與面板都不出現）。
     面板排在輸入框下面、把版面往下推，不蓋住輸入框（熊叔叔 12/23「表情符號會直接蓋到輸入，看不到點了什麼」）；點了面板不關，可以連點。 --}}
@php($pid = 'emoji-' . $for)
<div class="emoji-picker" data-emoji-for="{{ $for }}">
    <button type="button" class="emoji-toggle" aria-expanded="false" aria-controls="{{ $pid }}" hidden>
        <img src="{{ \App\Support\LuEmoji::src('char', 'happy') }}" alt="" width="24" height="24" loading="lazy"><span>表情</span>
    </button>
    @include('partials.emoji-panel', ['pid' => $pid])
</div>
