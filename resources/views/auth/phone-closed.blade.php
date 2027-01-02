@extends('layouts.app')

@section('title', '手機認證暫停中')

@section('main_class', 'wrap auth-card')

@section('content')
<h1>手機認證暫停中</h1>
<p>手機認證正在整理，現在不能填號碼，也收不到認證碼。整理好就會再打開。</p>
<p>急著要用的話，請寫信到 <a href="mailto:{{ $contact }}">{{ $contact }}</a>，寫您的會員編號（<strong>{{ $memberNo }}</strong>）和註冊用的電子郵件，打開的時候我們會通知您。</p>
<p class="hint">已經認證過、還沒到期的會員不受影響，照常使用。</p>
@endsection
