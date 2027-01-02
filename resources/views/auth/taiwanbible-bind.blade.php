@extends('layouts.app')

@section('title', '綁定台灣聖經網帳號')
@section('bare', 'auth')
@section('main_class', 'auth-page')

@section('content')
{{-- D-10 台灣聖經網登入：第一次從台灣聖經網連過來、還沒綁定的人看這頁（照舊站 tbt_pending 綁定頁）。
     勾確認＋用愛諾園帳密登入成功才綁定；帳密送到一般登入（login.store），帶一次性綁定碼 tbt_k。
     小布審 1b200e4 ①：確認框預設不勾、Email 不預填（台灣聖經網的信箱不一定是愛諾園的）；
     Asana 1221707469845351：舊站綁定頁 12/11～12/20 有 8 次進來 0 次送出，說明改成先講「這是愛諾園的密碼」、沒帳號怎麼辦。 --}}
<div class="auth-illustration" aria-hidden="true"><img src="{{ asset('images/welcome-hero.svg') }}" alt="" width="763" height="389"></div>
<div class="auth-panel">
    <div class="auth-box">
        <a class="auth-logo" href="{{ route('home') }}"><img src="{{ asset('images/brand/logo-mark.svg') }}" alt="愛諾園 首頁" width="90" height="90"></a>
        <h1>綁定台灣聖經網帳號</h1>
        <p class="auth-sub">您從台灣聖經網連過來，帳號 <strong>{{ $tbtU }}</strong> 還沒有綁定愛諾園帳號。</p>
        <p class="hint">第一次要請您用<strong>愛諾園</strong>的 Email 和密碼登入一次（不是台灣聖經網的密碼）。綁定以後，從台灣聖經網連過來就會直接登入。這個步驟 5 分鐘內有效。</p>
        @include('partials.auth-status')

        {{-- Asana 1221707469845351（12/26）：舊站換了新說明後，真實訪客仍然進來 0 次互動就離開，最可能是沒有愛諾園帳號。
             「沒帳號」的出路移到表單前面，手機第一屏就看得到；有帳號的人往下看「已經有愛諾園帳號」登入。 --}}
        <section class="tbt-no-account" aria-labelledby="tbt-no-account">
            <h2 id="tbt-no-account">還沒有愛諾園帳號？</h2>
            @if (config('loveuno.registration_open'))
                <p class="hint">請先<a href="{{ route('register') }}">註冊愛諾園帳號</a>。註冊、開通好以後，回台灣聖經網再點一次「愛諾園」，就會回到這一頁，用新帳號登入綁定。</p>
            @else
                <p class="hint">愛諾園目前沒有開放註冊。有問題請寫信到 <a href="mailto:{{ config('loveuno.contact_email') }}">{{ config('loveuno.contact_email') }}</a>。</p>
            @endif
        </section>

        <h2 id="tbt-have-account">已經有愛諾園帳號</h2>

        <form method="POST" action="{{ route('login.store') }}" novalidate aria-labelledby="tbt-have-account">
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
                       value="{{ old('email') }}" required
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
                <span class="auth-remember"><input id="tbt_confirm" name="tbt_confirm" type="checkbox" value="1"> <label for="tbt_confirm">綁定台灣聖經網帳號 {{ $tbtU }}（只有 {{ $tbtU }} 是您自己的台灣聖經網帳號才勾）</label></span>
            </div>
            <div class="auth-row">
                <a href="{{ route('password.request') }}">忘記愛諾園密碼</a>
            </div>

            <button type="submit" class="button auth-submit">登入並綁定</button>
        </form>
        <p class="hint">不想綁定？<a href="{{ route('home') }}">回愛諾園首頁</a>。綁定以後可以在「帳號管理」解除。</p>
    </div>
    <p class="auth-serve">網站服務由 中華基督教網路發展協會 提供<br><span lang="en">Serve by Chinese Christian Network Development Association</span></p>
</div>
<script src="{{ asset('js/password-show.js') }}?v={{ $appVersion }}" defer></script>
@endsection
