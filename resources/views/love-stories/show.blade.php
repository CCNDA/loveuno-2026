@extends('layouts.app')

@section('title', $story->title . '｜愛的見證')
@section('main_class', 'wrap wrap-wide center-main page-card')
@if ($story->status === 'approved')
    @php
        $ogDesc = $story->excerpt(120);
        $ogImage = $story->photo_path ? \App\Support\Seo::url('love-stories.photo', $story) : \App\Support\Seo::asset('images/app/icon-512.png');
    @endphp
    @section('description', $ogDesc)
    @push('head')
        <meta property="og:title" content="{{ $story->title }}｜愛的見證｜愛諾園">
        <meta property="og:type" content="article">
        <meta property="og:url" content="{{ \App\Support\Seo::url('love-stories.show', $story) }}">
        <meta property="og:site_name" content="愛諾園">
        <meta property="og:description" content="{{ $ogDesc }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta name="twitter:card" content="{{ $story->photo_path ? 'summary_large_image' : 'summary' }}">
        {{-- Article JSON-LD（第 5 項）：不放兩位會員的名字，作者、發行都寫協會 --}}
        {!! \App\Support\Seo::jsonLd(array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $story->title,
            'description' => $ogDesc,
            'image' => $ogImage,
            'url' => \App\Support\Seo::url('love-stories.show', $story),
            'datePublished' => $story->approved_at?->toAtomString(),
            'dateModified' => $story->updated_at?->toAtomString(),
            'inLanguage' => 'zh-Hant-TW',
            'author' => \App\Support\Seo::publisher(),
            'publisher' => \App\Support\Seo::publisher(),
        ])) !!}
    @endpush
@endif

@section('content')
{{-- 設計稿 PageViewLoveStory：標題、兩位的頭像＋名字（名字旁有已認證徽章）、內文、照片、「我要投稿」 --}}
{{-- 熊叔叔 12/15 TG：不要只有文字的連結，至少加 icon → 跟紙條、禮物頁一樣用 back-link＋返回圖示 --}}
<p class="meta"><a class="back-link" href="{{ route('love-stories.index') }}">@include('partials.icon', ['name' => 'back'])<span>回愛的見證</span></a></p>
<article aria-labelledby="story-title">
    <h1 id="story-title">{{ $story->title }}</h1>
    @if ($story->status !== 'approved')
        <p class="notice" role="status">{{ $story->status === 'pending' ? '審核中：管理員看過以後才會公開，現在只有您和管理員看得到。' : '這篇沒有公開。' }}</p>
    @endif
    @auth
    <ul class="story-couple">
        @foreach ([$story->male, $story->female] as $person)
            <li>
                @if ($person)
                    @include('partials.avatar', ['user' => $person, 'size' => 'md'])
                    {{-- 故事頁沒先排除封鎖（小布 12/15 審查）：封鎖關係的人只顯示名字 --}}
                    <span>@include('partials.member-name', ['u' => $person, 'blocked' => auth()->check() && in_array($person->id, auth()->user()->blockRelatedIds())])
                        @if ($person->approvedVerifications()->isNotEmpty()) <img src="{{ asset('images/brand/verified-badge.svg') }}" alt="已認證" width="15" height="15" class="verified-badge">@endif</span>
                @else
                    <span class="meta">（已經離開愛諾園的會員）</span>
                @endif
            </li>
        @endforeach
    </ul>
    @else
    <p class="meta">會員<a href="{{ route('login') }}">登入</a>後可以看到兩位的檔案。</p>
    @endauth
    @if ($story->photo_path)
        {{-- 頁面上照片裁成最高 420（object-fit: cover）；點了在同頁放大看整張（zoom.js 的 data-zoom，熊叔叔 12/8「要能點選放大，不然都沒辦法看到整張照片」） --}}
        <img src="{{ \App\Support\PhotoUrl::story($story, auth()->user()) }}" alt="{{ $story->title }}的照片（點了放大看整張）" class="story-photo" loading="lazy" style="{{ $story->photoFocusStyle() }}" data-zoom>
    @endif
    <div class="prose">{!! nl2br(e($story->body)) !!}</div>
</article>
<section class="card donate" aria-labelledby="submit-title">
    <h2 id="submit-title">投稿愛的見證</h2>
    <p>您在愛諾園找到了另一半嗎？歡迎投稿愛的見證，鼓勵其他還在愛諾園努力的朋友們！</p>
    <p><a class="button" href="{{ route('love-stories.create') }}">我要投稿</a></p>
</section>
@endsection
