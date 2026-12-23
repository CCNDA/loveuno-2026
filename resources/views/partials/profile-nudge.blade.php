{{-- 舊帳號檔案沒填齊的提醒條（熊叔叔 2026-12-21 按甲：不擋、登入後上方提醒、可以關掉；填齊就不再出現）。
     只給已開通的一般會員；個人資料、自我介紹、交友條件頁本身不顯示（人已經在填；12/23 加交友條件） --}}
@auth
    @php($u = auth()->user())
    {{-- Email／手機認證沒過（例如手機認證過期）時不顯示：那時去填、關掉都會被擋回認證頁（小雙 12/21）；協會帳號也不顯示 --}}
    @if (! $u->is_admin && $u->profile_completed_at !== null && $u->hasVerifiedEmail() && $u->hasValidPhone() && ! \App\Support\Onboarding::isWelcomeSender($u) && ! session('profile_nudge_off') && ! request()->routeIs('profile.edit', 'profile.intro', 'center.preferences'))
        @php($miss = \App\Support\Onboarding::missing($u))
        @if ($miss)
            <div class="profile-nudge" role="region" aria-label="檔案還沒填齊">
                <p>您的檔案還缺：{{ implode('、', $miss['labels']) }}。填好別人更認識您。
                    <a href="{{ route($miss['route']) }}">去填</a></p>
                <form method="POST" action="{{ route('profile.nudge.dismiss') }}">
                    @csrf
                    <button type="submit" class="profile-nudge-close" aria-label="關掉這次的提醒">×</button>
                </form>
            </div>
        @endif
    @endif
@endauth
