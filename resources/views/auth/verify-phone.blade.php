@extends('layouts.app')

@section('title', '手機認證')

@section('main_class', 'wrap auth-card')

@section('content')
<h1>{{ $changing ? '更換手機號碼' : '手機認證' }}</h1>
@if (! $changing && ! $expired && auth()->user() && ! \App\Support\Onboarding::done(auth()->user()))
    @include('partials.onboarding-steps', ['step' => 2])
@endif
@if ($expired && ! $manual)
    <p>您的手機認證已經超過 {{ \App\Support\Phone::VALID_MONTHS }} 個月，請重新認證一次（號碼沒換的話，直接按「寄認證碼」）。</p>
@elseif (! $changing && ! $manual)
    <p>電子郵件驗證好了！下一步：請驗證您的手機，驗證好再填個人資料、自我介紹，設定交友條件，帳號就開通了。</p>
@endif
@unless ($manual)
<p class="hint">收不到認證碼嗎？請先在下面填號碼，再用那支手機傳 WhatsApp 或簡訊到協會手機 <strong>{{ $helpSms }}</strong>（國外請打 {{ $helpIntl }}），寫您的會員編號（<strong>{{ $memberNo }}</strong>），我們收到後會用人工幫您完成認證。也可以寫信到 <a href="mailto:{{ $contact }}">{{ $contact }}</a>，信裡寫您註冊用的電子郵件。</p>
@endunless

@if ($manual)
    <h2>{{ $useWhatsapp ? '請用 WhatsApp 完成認證' : '請傳簡訊完成認證' }}</h2>
    <p>您填的號碼：<strong>{{ $manual }}</strong>。這個國家目前不寄簡訊，由同工人工認證。@if ($changing)認證好之前，原本的號碼照舊有效。@endif</p>
    @if ($useWhatsapp)
    <p>請用這支手機的 WhatsApp，把會員編號（<strong>{{ $memberNo }}</strong>）傳到協會手機 <strong>{{ $helpIntl }}</strong>。</p>
    <p><a class="button" href="{{ $whatsappUrl }}" target="_blank" rel="noopener noreferrer">開啟 WhatsApp 傳會員編號</a></p>
    @else
    <p>請用這支手機傳簡訊到協會手機 <strong>{{ $helpIntl }}</strong>，內容寫您的會員編號（<strong>{{ $memberNo }}</strong>）。</p>
    @endif
    <p class="hint">{{ $useWhatsapp ? '沒有 WhatsApp' : '簡訊傳不出去' }}的話，請寫信到 <a href="mailto:{{ $contact }}">{{ $contact }}</a>，寫會員編號、註冊用的電子郵件和上面這個號碼。我們會回信告訴您怎麼核對。</p>
    <form method="POST" action="{{ route('phone.reset') }}" class="phone-reset">
        @csrf
        <button type="submit" class="link-button">{{ $changing ? '不換了（原本的號碼還是認證過的）' : '號碼打錯了，重新填' }}</button>
    </form>
@elseif ($pending)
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
@else
    <form method="POST" action="{{ route('phone.send') }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '認證碼還沒寄出'])
        @include('partials.select-field', ['name' => 'phone_country', 'label' => '國碼', 'hint' => '常用的在最前面，其他照地區排。', 'options' => \App\Support\Phone::countryOptions(), 'aliases' => \App\Support\Phone::sharedOptions(), 'value' => old('phone_country', $country)])
        <div class="field">
            <label for="phone">手機號碼</label>
            <p id="phone-hint" class="hint">台灣：09 開頭的 10 碼，例如 0912345678；國外：先選國碼，再填門號（不含國碼）；有些國家目前不寄簡訊，填好後會告訴您怎麼用 WhatsApp 認證。一支手機只能認證一個帳號，不會顯示給其他會員。認證 {{ \App\Support\Phone::VALID_MONTHS }} 個月後要重新認證一次。</p>
            <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel-national" maxlength="16" value="{{ old('phone', $local) }}" required
                   aria-describedby="phone-hint @error('phone') phone-error @enderror" @error('phone') aria-invalid="true" @enderror>
            @error('phone')<p id="phone-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="button">寄認證碼</button>
    </form>
@endif

@unless ($changing)
    <form method="POST" action="{{ route('logout') }}" class="phone-reset">
        @csrf
        <button type="submit" class="link-button">先登出，等一下再來</button>
    </form>
@endunless
@endsection
