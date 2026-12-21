{{-- 新會員開通三步（熊叔叔 2026-12-21）：$step＝現在在第幾步（1 Email、2 手機、3 個人資料） --}}
<ol class="onboard-steps" aria-label="開通帳號的三個步驟">
    @foreach ([1 => '驗證 Email', 2 => '手機認證', 3 => '個人資料與自我介紹'] as $n => $label)
        <li @class(['is-done' => $n < $step, 'is-current' => $n === $step]) @if ($n === $step) aria-current="step" @endif>
            <span class="onboard-num" aria-hidden="true">{{ $n < $step ? '✓' : $n }}</span>
            <span>{{ $label }}@if ($n < $step)<span class="visually-hidden">（完成）</span>@endif</span>
        </li>
    @endforeach
</ol>
<p class="hint onboard-note">三步都完成，帳號才會開通。</p>
