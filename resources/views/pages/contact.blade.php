@extends('layouts.app')

@section('title', '聯絡我們')
@section('main_class', 'wrap wrap-wide center-main page-card')

@section('content')
{{-- 設計稿 PageContactUs（姓名、帳號、Email、聯絡事項、聯絡內容）＋舊站 info/contact.php 的提醒文字 --}}
<h1>聯絡我們</h1>
@if (session('contact_sent'))
{{-- 送出成功的那一次：只顯示確認，不再顯示空白表單（小秘 R-mira-1202-23：送出後看不出有沒有送出）。重新整理或再點進來才是表單 --}}
<section class="sent-card" role="status" aria-labelledby="sent-title" tabindex="-1" id="contact-sent" autofocus>
    <h2 id="sent-title">@include('partials.icon', ['name' => 'check'])<span>聯絡單已送出</span></h2>
    <p>我們已經收到您的聯絡內容，客服人員會儘快用您留的 Email 與您聯絡。這一頁可以關掉了。</p>
    <p class="contact-buttons"><a class="button" href="{{ route('home') }}">回首頁</a> <a class="button button-light" href="{{ route('contact') }}">再寫一張聯絡單</a></p>
</section>
@else
<p>請您填寫以下聯絡表格，我們的客服人員會儘快與您聯絡。</p>
<ul class="prose">
    <li>請您確實詳述您的問題，若您只寫「無法登入」，我們也無法協助處理。</li>
    <li>如果您忘記密碼，請使用<a href="{{ route('password.request') }}">忘記密碼</a>功能，客服人員無法告訴您原本的密碼。</li>
</ul>

<form method="POST" action="{{ route('contact.store') }}" class="form form-wide form-grid contact-form" novalidate>
    @csrf
    @include('partials.errors', ['title' => '還沒有送出'])
    @php($me = auth()->user())
    @foreach ([['name', '姓名', 'text', 30, $me?->name, 'name'], ['email', '回覆用的 Email', 'email', 100, $me?->email, 'email']] as [$key, $label, $type, $max, $default, $ac])
        <div class="field">
            <label data-ui-terms for="{{ $key }}">{{ $label }}</label>
            <input id="{{ $key }}" name="{{ $key }}" type="{{ $type }}" maxlength="{{ $max }}" autocomplete="{{ $ac }}" value="{{ old($key, $default) }}" required
                   @error($key) aria-invalid="true" aria-describedby="{{ $key }}-error" @enderror>
            @error($key)<p id="{{ $key }}-error" class="field-error">{{ $message }}</p>@enderror
        </div>
    @endforeach
    @if ($me)
        <p class="hint">會一起附上您的會員編號（{{ $me->id }}），方便我們查詢。</p>
    @endif
    @include('partials.select-field', ['name' => 'subject', 'label' => '聯絡事項', 'options' => \App\Models\ContactMessage::SUBJECTS, 'value' => old('subject', request('subject')), 'required' => true])
    <div class="field">
        <label for="body">聯絡內容</label>
        <p id="body-hint" class="hint">1000 字以內。</p>
        <textarea id="body" name="body" rows="8" maxlength="1000" required data-count
                  aria-describedby="body-hint body-count @error('body') body-error @enderror" @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
        <p id="body-count" class="char-count" aria-live="off"><span>{{ mb_strlen(old('body', '')) }}</span>/1000</p>
        @error('body')<p id="body-error" class="field-error">{{ $message }}</p>@enderror
    </div>
    {{-- 擋機器人：這一格人看不到，有填就當成機器人（取代舊站的「系統安全碼」圖片，不用看圖打字） --}}
    <div class="hp-field" aria-hidden="true">
        <label for="website">請不要填這一格</label>
        <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
    </div>
    {{-- 機器人驗證（Cloudflare Turnstile；熊叔叔 11/6 照設計 785:10490 加）：有設金鑰才出現 --}}
    @if (\App\Support\Turnstile::enabled())
        <div id="turnstile" tabindex="-1" class="field contact-turnstile">
            <div class="cf-turnstile" data-sitekey="{{ config('loveuno.turnstile.site') }}" data-language="zh-tw"></div>
            @error('turnstile')<p id="turnstile-error" class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif
    <p class="contact-buttons">
        <button type="button" id="contact-preview-btn" class="button button-light" hidden>預覽</button>
        <button type="submit" class="button">送出</button>
    </p>
</form>
{{-- 預覽對話框：內容由 contact-preview.js 用 textContent 填 --}}
<dialog id="contact-preview" class="contact-preview" aria-labelledby="contact-preview-title">
    <h2 id="contact-preview-title">確認要送出的內容</h2>
    <dl>
        <div><dt>姓名</dt><dd data-preview="name"></dd></div>
        <div><dt>回覆用的 Email</dt><dd data-preview="email"></dd></div>
        <div><dt>聯絡事項</dt><dd data-preview="subject"></dd></div>
        <div><dt>聯絡內容</dt><dd data-preview="body"></dd></div>
    </dl>
    <p class="contact-buttons">
        <button type="button" class="button button-light" data-preview-edit>修改</button>
        <button type="button" class="button" data-preview-send>送出</button>
    </p>
</dialog>
<script src="{{ asset('js/char-count.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/contact-preview.js') }}?v={{ $appVersion }}" defer></script>
@if (\App\Support\Turnstile::enabled())<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>@endif
@endif
@endsection
