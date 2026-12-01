@extends('layouts.app')

@section('title', '會員帳號已停用')

@section('content')
<h1>此會員帳號有問題，已停用</h1>
<p>目前看不到這位會員的個人檔案。</p>
<p><a class="button button-secondary" href="{{ route('members.index') }}">回到認識朋友</a></p>
@endsection
