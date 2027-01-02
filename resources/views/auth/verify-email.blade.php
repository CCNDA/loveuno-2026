@extends('layouts.app')

@section('title', '請驗證電子郵件')

@section('main_class', 'wrap auth-card')

@section('content')
@if (auth()->user()->email_bounced_at)
<h1>您的電子郵件收不到信</h1>
<p>我們寄到 <strong>{{ auth()->user()->email }}</strong> 的信被退回來了，所以先暫停寄通知信給您（有人送禮物、傳紙條時，您會收不到通知）。</p>
<p>請選一個：</p>
<h2>這個信箱其實可以用</h2>
<p class="hint">按下面的按鈕，我們重寄一封驗證信；點了信裡的連結，就會恢復寄信。</p>
<form method="POST" action="{{ route('verification.send') }}">
    @csrf
    <button type="submit" class="button">重新寄驗證信</button>
</form>
@include('auth.partials.change-email')
@else
{{-- 設計稿 忘記密碼／驗證頁（209:21695、209:21692）：上面一個大圖示、置中的小卡 --}}
<img class="auth-card-icon" src="{{ asset('images/brand/auth-mail.svg') }}" alt="" width="96" height="96">
@if (auth()->user()->legacy_dormant_hidden)
<h1>歡迎回來！請先確認信箱</h1>
<p>您很久沒有登入了，為了確認這個信箱還是您的，請重新驗證一次。您的資料都還在，驗證好就可以繼續用；在那之前，其他會員看不到您。</p>
@else
<h1>請到信箱收驗證信</h1>
@endif
<p>驗證信寄到 <strong>{{ auth()->user()->email }}</strong>，請點信裡的連結完成驗證。連結 60 分鐘內有效。</p>
<p class="hint">沒收到，或連結過期了：請看一下垃圾郵件匣，或按下面的按鈕重寄。</p>

<form method="POST" action="{{ route('verification.send') }}">
    @csrf
    <button type="submit" class="button">重新寄驗證信</button>
</form>
{{-- 信箱打錯、或舊信箱不能用了：每個還沒驗證的人都可以在這裡換 --}}
<div class="reverify-change">
@include('auth.partials.change-email')
</div>
@endif
@endsection
