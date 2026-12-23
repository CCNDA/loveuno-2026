{{-- 新會員開通三步（熊叔叔 2026-12-21）：$step＝現在在第幾步（1 Email、2 手機、3 個人資料）。
     第 3 步裡又分三小步（熊叔叔 12/23 加交友條件）：$sub＝1 個人資料、2 自我介紹、3 交友條件 --}}
<ol class="onboard-steps" aria-label="開通帳號的三個步驟">
    @foreach ([1 => '驗證 Email', 2 => '手機認證', 3 => '個人資料、自我介紹、交友條件'] as $n => $label)
        <li @class(['is-done' => $n < $step, 'is-current' => $n === $step]) @if ($n === $step) aria-current="step" @endif>
            <span class="onboard-num" aria-hidden="true">{{ $n < $step ? '✓' : $n }}</span>
            <span>{{ $label }}@if ($n < $step)<span class="visually-hidden">（完成）</span>@endif</span>
        </li>
    @endforeach
</ol>
@isset($sub)
    <p class="hint onboard-note">
        @foreach ([1 => '個人資料', 2 => '自我介紹', 3 => '交友條件'] as $n => $label)
            @if ($n > 1)
                →
            @endif
            @if ($n === $sub)
                <strong aria-current="step">{{ $label }}</strong>
            @elseif ($n < $sub)
                {{ $label }}<span aria-hidden="true">✓</span><span class="visually-hidden">（完成）</span>
            @else
                {{ $label }}
            @endif
        @endforeach
    </p>
@endisset
<p class="hint onboard-note">三步都完成，帳號才會開通。</p>
