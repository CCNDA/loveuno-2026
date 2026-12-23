@extends('layouts.app')

@section('title', '綁定台灣聖經網帳號')
@section('bare', 'auth')
@section('main_class', 'auth-page')

@section('content')
{{-- D-10 台灣聖經網登入：第一次從台灣聖經網連過來、還沒綁定的人看這頁（照舊站 tbt_pending 綁定頁）。
     勾確認＋用愛諾園帳密登入成功才綁定；帳密送到一般登入（login.store），帶一次性綁定碼 tbt_k。 --}}
<div class="auth-illustration" aria-hidden="true"><img src="{{ asset('images/welcome-hero.svg') }}" alt="" width="763" height="389"></div>
<div class="auth-panel">
    <div class="auth-box">
        <a class="auth-logo" href="{{ route('home') }}"><img src="{{ asset('images/brand/logo-mark.svg') }}" alt="愛諾園 首頁" width="90" height="90"></a>
        <h1>綁定台灣聖經網帳號</h1>
        <p class="auth-sub">您從台灣聖經網連過來，帳號 <strong>{{ $tbtU }}</strong> 還沒有綁定愛諾園帳號。</p>
        <p class="hint">請用您的愛諾園 Email 和密碼登入一次，綁定以後從台灣聖經網連過來就會直接登入。這個步驟 5 分鐘內有效。</p>
        @include('partials.auth-status')

        <form method="POST" action="{{ route('login.store') }}" novalidate>
            @csrf
            <input type="hidden" name="tbt_k" value="{{ $tbtK }}">

            @if ($errors->any())
                <div class="error-summary" role="alert" aria-labelledby="error-title">
                    <h2 id="error-title">登入沒有成功</h2>
                    <ul>
                        @foreach ($errors->messages() as $field => $messages)
                            @foreach ($messages as $message)
                                <li><a href="#{{ $field }}">{{ $message }}</a></li>
                            @endforeach
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="auth-field">
                <label for="email">愛諾園 Email</label>
                <input id="email" name="email" type="email" inputmode="email" autocomplete="username"
                       value="{{ old('email', $tbtE) }}" required
                       @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            </div>
            @error('email')<p id="email-error" class="field-error">{{ $message }}</p>@enderror

            <div class="auth-field auth-field-password">
                <label for="password">愛諾園密碼</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required
                       @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                <button type="button" class="password-show" aria-controls="password" aria-pressed="false" hidden>
                    <img src="{{ asset('images/brand/eye.svg') }}" alt="" width="24" height="24"><span class="visually-hidden">顯示密碼</span>
                </button>
            </div>
            @error('password')<p id="password-error" class="field-error">{{ $message }}</p>@enderror

            <div class="auth-row">
                <span class="auth-remember"><input id="tbt_confirm" name="tbt_confirm" type="checkbox" value="1" checked> <label for="tbt_confirm">同時綁定台灣聖經網帳號 {{ $tbtU }}</label></span>
            </div>
            <div class="auth-row">
                <a href="{{ route('password.request') }}">忘記密碼</a>
                @if (config('loveuno.registration_open'))<a href="{{ route('register') }}">還沒有愛諾園帳號</a>@endif
            </div>

            <button type="submit" class="button auth-submit">登入並綁定</button>
        </form>
        <p class="hint">不想綁定？<a href="{{ route('home') }}">回愛諾園首頁</a>。綁定以後可以在「帳號管理」解除。</p>
    </div>
    <p class="auth-serve">網站服務由 中華基督教網路發展協會 提供<br><span lang="en">Serve by Chinese Christian Network Development Association</span></p>
</div>
<script src="{{ asset('js/password-show.js') }}?v={{ $appVersion }}" defer></script>
@endsection
