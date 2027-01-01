@extends('layouts.app')

@section('title', '手機認證')

@section('main_class', 'wrap auth-card')

@section('content')
<h1>{{ $changing ? '更換手機號碼' : '手機認證' }}</h1>
@if (! $changing && ! $expired && auth()->user() && ! \App\Support\Onboarding::done(auth()->user()))
    @include('partials.onboarding-steps', ['step' => 2])
@endif
@if ($expired)
    <p>您的手機認證已經超過 {{ \App\Support\Phone::VALID_MONTHS }} 個月，請重新認證一次（號碼沒換的話，直接按「寄認證碼」）。</p>
@elseif (! $changing)
    <p>電子郵件驗證好了！下一步：請驗證您的手機，驗證好再填個人資料、自我介紹，設定交友條件，帳號就開通了。</p>
@endif
<p class="hint">收不到認證碼嗎？請用要認證的那支手機，傳簡訊到協會手機 <strong>{{ $helpSms }}</strong>，簡訊內容寫您的會員編號（<strong>{{ $memberNo }}</strong>），我們收到後會用人工幫您完成認證。也可以寫信到 <a href="mailto:{{ $contact }}">{{ $contact }}</a>，信裡寫您註冊用的電子郵件。</p>

@if ($pending)
    <h2>輸入認證碼</h2>
    <p>認證碼已經用簡訊寄到 <strong>{{ $pending }}</strong>，{{ $minutes }} 分鐘內有效。</p>
    <form method="POST" action="{{ route('phone.verify') }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '還沒有認證成功'])
        <div class="field">
            <label for="code">認證碼（6 個數字）</label>
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required
                   @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
            @error('code')<p id="code-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="button">確定送出</button>
    </form>
    <form method="POST" action="{{ route('phone.reset') }}" class="phone-reset">
        @csrf
        <button type="submit" class="link-button">{{ $changing ? '不換了（原本的號碼還是認證過的）' : '號碼打錯了，或要重寄認證碼' }}</button>
    </form>
    @if ($smsFailed && ! $changing && str_starts_with($pending, '+86-'))
        <h2>一直收不到簡訊？</h2>
        <form method="POST" action="{{ route('phone.wechat') }}">
            @csrf
            <input type="hidden" name="phone_country" value="86">
            <input type="hidden" name="phone" value="{{ \App\Support\Phone::split($pending)[1] }}">
            <p id="wechat-hint" class="hint">中國大陸的手機可以改用微信認證。這要等我們人工核對，會比簡訊慢。</p>
            <button type="submit" class="button button-secondary" aria-describedby="wechat-hint">用微信認證</button>
        </form>
    @endif
@elseif ($wechatPhone)
    <h2>用微信認證（中國大陸手機）</h2>
    <p>您要認證的手機：<strong>{{ $wechatPhone }}</strong></p>
    <ol class="wechat-steps">
        <li>請用<strong>綁定這支手機號碼</strong>的微信，加我們的微信：<strong>{{ $wechat }}</strong></li>
        <li>加好之後，把您的會員編號 <strong>{{ $memberNo }}</strong> 傳給我們。</li>
        <li>我們核對後，會幫您完成認證。完成後再打開愛諾園，就可以繼續。</li>
    </ol>
    <form method="POST" action="{{ route('phone.reset') }}" class="phone-reset">
        @csrf
        <button type="submit" class="link-button">號碼打錯了，或想改用簡訊認證</button>
    </form>
@else
    <form method="POST" action="{{ route('phone.send') }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '認證碼還沒寄出'])
        @include('partials.select-field', ['name' => 'phone_country', 'label' => '國碼', 'options' => \App\Support\Phone::COUNTRIES, 'value' => old('phone_country', $country)])
        <div class="field">
            <label for="phone">手機號碼</label>
            <p id="phone-hint" class="hint">台灣：09 開頭的 10 碼，例如 0912345678；國外：先選國碼，再填門號（不含國碼）。一支手機只能認證一個帳號，不會顯示給其他會員。認證 {{ \App\Support\Phone::VALID_MONTHS }} 個月後要重新認證一次。</p>
            <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel-national" maxlength="16" value="{{ old('phone', $local) }}" required
                   aria-describedby="phone-hint @error('phone') phone-error @enderror" @error('phone') aria-invalid="true" @enderror>
            @error('phone')<p id="phone-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        @include('partials.sms-consent')
        <button type="submit" class="button">寄認證碼</button>
        @if ($smsFailed && ! $changing)
            <h2>一直收不到簡訊？</h2>
            <p id="wechat-hint" class="hint">中國大陸的手機可以改用微信認證：國碼選中國大陸、填剛才那支手機號碼，再按下面這顆。這要等我們人工核對，會比簡訊慢。</p>
            <button type="submit" formaction="{{ route('phone.wechat') }}" class="button button-secondary" aria-describedby="wechat-hint">用微信認證</button>
        @endif
    </form>
@endif

@unless ($changing)
    <form method="POST" action="{{ route('logout') }}" class="phone-reset">
        @csrf
        <button type="submit" class="link-button">先登出，等一下再來</button>
    </form>
@endunless
@endsection
