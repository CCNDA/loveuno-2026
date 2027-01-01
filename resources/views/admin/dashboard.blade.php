@extends('layouts.app')

@section('title', '管理後台')

@section('content')
<h1>管理後台</h1>
@php($todo = array_sum(array_column($items, 'todo')))
<p class="meta">@if ($todo > 0)現在有 {{ $todo }} 件等著處理。@else 現在沒有等著處理的事。@endif</p>
<ul class="admin-cards">
    @foreach ($items as $it)
        <li class="admin-card{{ $it['todo'] > 0 ? ' has-todo' : '' }}">
            <a href="{{ route($it['route']) }}">
                <span class="admin-card-title">{{ $it['label'] }}</span>
                @if ($it['todo'] !== null)<span class="admin-card-todo"><span class="admin-card-num">{{ $it['todo'] }}</span> {{ $it['unit'] }}</span>@endif
                <span class="admin-card-desc">{{ $it['desc'] }}</span>
            </a>
        </li>
    @endforeach
</ul>
@endsection
