{{-- 頁首的標題、描述、canonical、OG（Asana 1221726758472964 第 2、3 項）。文案在 config/seo.php。
     yieldContent 拿到的是已經跳脫過的字（@section('title', $x) 會先 e()），所以這裡用 {!! !!} 輸出、config 的字自己先 e() --}}
@php
    $seoPage = isset($exception) ? null : \App\Support\Seo::page(request());
    $seoTitle = trim($__env->yieldContent('title'));
    if ($seoTitle === '' && ! empty($seoPage['title'])) {
        $seoTitle = e($seoPage['title']);
    }
    $seoFullTitle = ($seoTitle !== '' ? $seoTitle.'｜' : '').'愛諾園';
    $seoDesc = trim($__env->yieldContent('description'));
    if ($seoDesc === '') {
        $seoDesc = e($seoPage['description'] ?? config('seo.default_description'));
    }
    $canonical = isset($exception) ? null : \App\Support\Seo::canonical(request());
@endphp
<title>{!! $seoFullTitle !!}</title>
<meta name="description" content="{!! $seoDesc !!}">
@if ($canonical)
<link rel="canonical" href="{{ $canonical }}">
@unless (request()->routeIs('love-stories.show')){{-- 見證單篇自己有 og:type article＋照片 --}}
<meta property="og:title" content="{!! $seoFullTitle !!}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:site_name" content="愛諾園">
<meta property="og:description" content="{!! $seoDesc !!}">
<meta property="og:image" content="{{ \App\Support\Seo::ogImage() }}">
<meta name="twitter:card" content="summary">
@endunless
@endif
