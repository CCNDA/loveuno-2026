{{-- 新會員開通三步（熊叔叔 2026-12-21）：$step＝現在在第幾步（1 Email、2 手機、3 個人資料）。
     第 3 步裡又分三小步（熊叔叔 12/23 加交友條件）：$sub＝1 個人資料、2 自我介紹、3 交友條件。
     已完成的小步可以點回去看、改（熊叔叔 12/23 21:4x「如果我想回頭看前面的步驟能怎麼做？」）；還沒到的不給連結。
     點回去的頁面是自動存檔、沒有存檔鈕，所以後面的步驟已經能走時，加一個「繼續下一步」帶回去 --}}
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
        @php($subRoutes = [1 => 'profile.edit', 2 => 'profile.intro', 3 => 'center.preferences'])
        @foreach ([1 => '個人資料', 2 => '自我介紹', 3 => '交友條件'] as $n => $label)
            @if ($n > 1)
                →
            @endif
            @if ($n === $sub)
                <strong aria-current="step">{{ $label }}</strong>
            @elseif ($n < $sub)
                <a href="{{ route($subRoutes[$n]) }}">{{ $label }}</a><span aria-hidden="true">✓</span><span class="visually-hidden">（完成，可以點回去看）</span>
            @else
                {{ $label }}
            @endif
        @endforeach
    </p>
    @auth
        @php($nextSub = array_search(\App\Support\Onboarding::nextRoute(auth()->user()), $subRoutes, true))
        @if ($nextSub !== false && $nextSub > $sub && ! \App\Support\Onboarding::done(auth()->user()))
            <p class="onboard-note"><a href="{{ route($subRoutes[$nextSub]) }}" data-onboard-next>這頁改好了，繼續下一步：{{ [1 => '個人資料', 2 => '自我介紹', 3 => '交友條件'][$nextSub] }} →</a></p>
        @endif
    @endauth
@endisset
<p class="hint onboard-note">三步都完成，帳號才會開通。</p>
