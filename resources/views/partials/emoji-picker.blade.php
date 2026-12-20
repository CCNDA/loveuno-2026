{{-- 愛諾園表情選擇器：按「表情」打開面板，點一個表情就在游標位置插入代碼（例如 [lu:char-amen]），送出後顯示成小圖。
     用法：@include('partials.emoji-picker', ['for' => 'body'])，for＝要插入的 textarea id。
     面板用原生 popover：點外面或按 Esc 會關；分頁用 tablist（左右鍵切換）。熊叔叔 12/19 決定先做紙條（Asana 1221412822361407）。 --}}
@php($pid = 'emoji-' . $for)
<div class="emoji-picker" data-emoji-for="{{ $for }}">
    <button type="button" class="emoji-toggle" popovertarget="{{ $pid }}" aria-controls="{{ $pid }}">
        <img src="{{ \App\Support\LuEmoji::src('char', 'happy') }}" alt="" width="24" height="24" loading="lazy"><span>表情</span>
    </button>
    <div id="{{ $pid }}" class="emoji-panel" popover aria-label="選一個表情插入">
        <div class="emoji-tabs" role="tablist" aria-label="表情分類">
            @foreach (\App\Support\LuEmoji::TABS as $set => $tabName)
                <button type="button" role="tab" id="{{ $pid }}-tab-{{ $set }}" aria-controls="{{ $pid }}-{{ $set }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}">{{ $tabName }}</button>
            @endforeach
            <button type="button" class="emoji-close" popovertarget="{{ $pid }}" popovertargetaction="hide" aria-label="關閉表情面板">×</button>
        </div>
        @foreach (\App\Support\LuEmoji::SETS as $set => $groups)
            <div class="emoji-tabpanel" role="tabpanel" id="{{ $pid }}-{{ $set }}" aria-labelledby="{{ $pid }}-tab-{{ $set }}" @unless($loop->first) hidden @endunless>
                @foreach ($groups as $groupName => $items)
                    <p class="emoji-group">{{ $groupName }}</p>
                    <ul class="emoji-grid">
                        @foreach ($items as $name => $label)
                            <li><button type="button" data-emoji="{{ \App\Support\LuEmoji::code($set, $name) }}" title="{{ $label }}">
                                <img src="{{ \App\Support\LuEmoji::src($set, $name) }}" alt="{{ $label }}" width="40" height="40" loading="lazy" decoding="async">
                            </button></li>
                        @endforeach
                    </ul>
                @endforeach
            </div>
        @endforeach
        <p class="emoji-status visually-hidden" role="status" aria-live="polite"></p>
    </div>
</div>
