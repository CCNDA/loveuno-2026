@extends('layouts.app')

@section('title', $item->title . '｜站務公告')
@section('description', (fn ($t) => (function_exists('grapheme_strlen') ? grapheme_strlen($t) : mb_strlen($t)) > 120 ? (function_exists('grapheme_substr') ? grapheme_substr($t, 0, 120) : mb_substr($t, 0, 120)).'…' : $t)(preg_replace('/\s+/u', ' ', trim((string) $item->body))))
@section('main_class', 'wrap wrap-wide center-main page-card')

@section('content')
{{-- 熊叔叔 12/15 TG：不要只有文字的連結，至少加 icon → 跟紙條、禮物頁一樣用 back-link＋返回圖示 --}}
<p class="meta"><a class="back-link" href="{{ route('news.index') }}">@include('partials.icon', ['name' => 'back'])<span>回站務公告</span></a></p>
<article aria-labelledby="news-title" class="news-article">
    {{-- 設計稿 站務公告_article 163:31161：上插圖、標題、站務公告標籤＋日期、內文 --}}
    <div class="about-hero news-hero"><img src="{{ asset('images/covers/cover-2.svg') }}" alt="" width="551" height="165"></div>
    <h1 id="news-title">{{ $item->title }}</h1>
    <p class="meta">
        @if ($item->isPublished())
            <span class="news-tag">站務公告</span> <time datetime="{{ $item->published_at->toIso8601String() }}">{{ $item->published_at->shown()->format('Y/n/j') }}</time>
        @else
            <span class="tag">還沒發佈（只有管理員看得到）</span>
        @endif
    </p>
    <div class="prose">{!! nl2br(e($item->body)) !!}</div>
</article>
@endsection
