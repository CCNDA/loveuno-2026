{{-- 會員檔案的戀愛履歷（2027-01-01 熊叔叔看過對照圖選的版面）：膠囊 → 對愛情的期許 → 我的想法 → 最難忘的一段。
     $love 是 LoveHistory::display() 的結果，不顯示的答案在那裡就拿掉了。題目和答案一律 dt／dd 成對，螢幕閱讀器才念得出哪一題。 --}}
<h3 class="profile-subtitle" id="love-title">戀愛履歷</h3>
@if (! empty($love['facts']))
    <ul class="pf-quick" aria-label="感情狀態與戀愛經驗">
        @foreach ($love['facts'] as $label => $value)
            <li class="pf-pill"><span class="visually-hidden">{{ $label }}：</span>{{ $value }}</li>
        @endforeach
    </ul>
@endif
@if ($love['note'] !== '' || $love['way'] !== '')
    {{-- 只填了其中一題時，卡片標題就用那一題，不會出現空的標題 --}}
    <section class="verse-card love-hope" aria-labelledby="love-hope-title">
        <h4 class="verse-card-title" id="love-hope-title">@include('members.partials.profile-icon', ['name' => 'heart'])<span>{{ $love['note'] !== '' ? '對愛情的期許' : '希望的戀愛方式' }}</span></h4>
        <p class="love-text">{!! nl2br(e($love['note'] !== '' ? $love['note'] : $love['way'])) !!}</p>
        @if ($love['note'] !== '' && $love['way'] !== '')
            <dl class="love-extra pf-item"><dt>希望的戀愛方式</dt><dd>{{ $love['way'] }}</dd></dl>
        @endif
    </section>
@endif
@if (! empty($love['thoughts']) || ! empty($love['memory']) || $love['reason'] !== '')
    <div class="pf-groups">
        @if (! empty($love['thoughts']))
            <section class="pf-group" aria-labelledby="love-thoughts-title">
                <h4 class="pf-group-title" id="love-thoughts-title">@include('members.partials.profile-icon', ['name' => 'thought'])<span>我的想法</span></h4>
                <dl class="love-thoughts">
                    @foreach ($love['thoughts'] as $label => $value)
                        <div @class(['is-wide' => mb_strlen($value) > 8])><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
            </section>
        @endif
        @if (! empty($love['memory']) || $love['reason'] !== '')
            <section class="pf-group" aria-labelledby="love-memory-title">
                <h4 class="pf-group-title" id="love-memory-title">@include('members.partials.profile-icon', ['name' => 'verse'])<span>最難忘的一段</span></h4>
                <dl class="pf-grid">
                    @foreach ($love['memory'] as $label => $value)
                        <div class="pf-item"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                    @if ($love['reason'] !== '')
                        <div class="love-reason"><dt class="visually-hidden">最難忘的原因</dt><dd class="love-text">{!! nl2br(e($love['reason'])) !!}</dd></div>
                    @endif
                </dl>
            </section>
        @endif
    </div>
@endif
