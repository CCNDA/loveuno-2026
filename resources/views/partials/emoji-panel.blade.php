{{-- 表情面板本體（96 個表情、兩個分頁）。$pid＝面板 id。由 partials/emoji-picker（一框一面板）與 partials/emoji-panel-shared（整頁共用）引用。 --}}
<div id="{{ $pid }}" class="emoji-panel" role="group" aria-label="選表情插入" hidden>
    <div class="emoji-tabs" role="tablist" aria-label="表情分類">
        @foreach (\App\Support\LuEmoji::TABS as $set => $tabName)
            <button type="button" role="tab" id="{{ $pid }}-tab-{{ $set }}" aria-controls="{{ $pid }}-{{ $set }}"
                    aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}">{{ $tabName }}</button>
        @endforeach
        <button type="button" class="emoji-close" aria-label="收起表情面板">×</button>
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
