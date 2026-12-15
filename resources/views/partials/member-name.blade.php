{{-- 會員名字：打得開檔案頁就連過去；打不開（沒手機認證等）只顯示名字，不放會 404 的連結（2026-12-15 熊叔叔 TG 選乙）。
     用法：@include('partials.member-name', ['u' => $user]) --}}
@if ($u->profileOpenTo(auth()->user()))<a href="{{ route('members.show', $u) }}">{{ $u->name }}</a>@else<span class="member-closed">{{ $u->name }}@if ($u->profileClosedForVerification())<small class="member-closed-note">（對方尚未完成認證）</small>@endif</span>@endif