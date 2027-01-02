@extends('layouts.app')

{{-- 維護中（php artisan down）：設計稿 406（730:9285）「網站維護中...... Under Construction」 --}}
{{-- 「Under Construction」這串 1/1 切換手冊 T-0-9 拿來分新舊站（舊站 503 頁沒有），不要拿掉 --}}
{{-- 不要用 artisan down --render：那會在下指令當下先畫好這頁，預計時間就凍結（之後改 .env 也不會變）；照手冊用 down --secret（小布 12/24） --}}
@section('title', '網站維護中')

@section('content')
@php($maintAt = \App\Support\MaintUntil::at())
<div class="error-hero">
    <img src="{{ asset('images/errors/maintenance.svg') }}" alt="" width="650" height="528">
    <h1>網站維護中……<span lang="en">Under Construction</span></h1>
    <p>我們正在更新網站，請稍後再回來。</p>
    @if ($maintAt !== null)
        <p class="maint-until">預計 <time datetime="{{ $maintAt->toIso8601String() }}">{{ \App\Support\MaintUntil::format($maintAt) }}</time> 重新開放。</p>
    @endif
</div>
@endsection
