@extends('layouts.app')

@section('title', '從台灣聖經網連過來')
@section('bare', 'auth')
@section('main_class', 'auth-page')

@section('content')
{{-- D-10 台灣聖經網登入：已經登入愛諾園時從台灣聖經網連過來，不自動登出、不自動切換帳號，只說目前登入誰。
     mode=bind：這個台灣聖經網帳號還沒綁定（小布審 1b200e4 ③）；
     mode=switch：這個台灣聖經網帳號綁的是另一個愛諾園帳號（小布複審 73f3ed2 第 1 點：自動切換＝登入 CSRF）。
     不透露綁的是哪個帳號；要換就自己按登出（有 CSRF 的一般登出），再從台灣聖經網連過來一次。 --}}
<div class="auth-illustration" aria-hidden="true"><img src="{{ asset('images/welcome-hero.svg') }}" alt="" width="763" height="389"></div>
<div class="auth-panel">
    <div class="auth-box">
        <a class="auth-logo" href="{{ route('home') }}"><img src="{{ asset('images/brand/logo-mark.svg') }}" alt="愛諾園 首頁" width="90" height="90"></a>
        @if ($mode === 'switch')
            <h1>切換愛諾園帳號</h1>
            <p class="auth-sub">您從台灣聖經網連過來，帳號 <strong>{{ $tbtU }}</strong> 綁定的是另一個愛諾園帳號。</p>
            <p>您目前登入的是愛諾園帳號 <strong>{{ $me->name }}</strong>（{{ $me->email }}）。</p>
            <p class="hint">要切換的話，請先登出，再回台灣聖經網點一次「愛諾園」。</p>
        @else
            <h1>綁定台灣聖經網帳號</h1>
            <p class="auth-sub">您從台灣聖經網連過來，帳號 <strong>{{ $tbtU }}</strong> 還沒有綁定愛諾園帳號。</p>
            <p>您目前登入的是愛諾園帳號 <strong>{{ $me->name }}</strong>（{{ $me->email }}）。</p>
            <p class="hint">要綁定的話，請先登出，再回台灣聖經網點一次「愛諾園」，在綁定頁用要綁定的愛諾園帳號登入。</p>
        @endif
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="button auth-submit">登出</button>
        </form>
        <p class="hint">不用的話，<a href="{{ route('home') }}">繼續使用愛諾園</a>。</p>
    </div>
    <p class="auth-serve">網站服務由 中華基督教網路發展協會 提供<br><span lang="en">Serve by Chinese Christian Network Development Association</span></p>
</div>
@endsection
