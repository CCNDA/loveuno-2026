@extends('layouts.app')

@section('title', '內容管理')

@section('content')
<h1>內容管理</h1>
<p class="hint">日記、代禱事項、留言的隱藏／恢復／刪除。隱藏後別人看不到，作者自己看得到「管理員已隱藏」的標示；刪除救不回來。每個動作都要寫原因，會記在作者的會員管理頁。</p>

<form method="GET" action="{{ route('admin.content') }}" class="form admin-search" role="search">
    <div class="field">
        <label for="content-q">關鍵字（標題、內文、留言）</label>
        <input id="content-q" type="search" name="q" value="{{ $q }}" maxlength="100">
    </div>
    <div class="field">
        <label for="content-member">會員編號</label>
        <input id="content-member" type="number" name="member" value="{{ $member }}" min="1" inputmode="numeric">
    </div>
    <div class="field">
        <label for="content-type">種類</label>
        <select id="content-type" name="type">
            @foreach (['all' => '全部', 'diary' => '心情日記', 'prayer' => '代禱事項', 'comment' => '留言'] as $v => $t)
                <option value="{{ $v }}" @selected($type === $v)>{{ $t }}</option>
            @endforeach
        </select>
    </div>
    <div class="field-check">
        <input id="content-hidden" type="checkbox" name="hidden" value="1" @checked($onlyHidden)>
        <label for="content-hidden">只看已隱藏的</label>
    </div>
    <button type="submit" class="button">搜尋</button>
</form>

@php($back = http_build_query(array_filter(['q' => $q, 'member' => $member, 'type' => $type === 'all' ? '' : $type, 'hidden' => $onlyHidden ? '1' : ''])))
<datalist id="content-reasons">
    @foreach ($reasons as $r)<option value="{{ $r }}">@endforeach
</datalist>

@if ($type !== 'comment')
<section aria-labelledby="content-diaries-title">
    <h2 id="content-diaries-title">日記與代禱事項</h2>
    <p class="meta">{{ $diaries->count() }} 篇@if ($diaries->count() >= $limit)（只列最新 {{ $limit }} 篇，請加條件縮小範圍）@endif</p>
    @if ($diaries->isEmpty())
        <p>沒有符合的日記。</p>
    @else
        <ol class="report-list">
            @foreach ($diaries as $d)
                @include('admin.partials.content-item', [
                    'anchor' => 'd' . $d->id,
                    'heading' => ($d->is_prayer ? '代禱事項' : '心情日記') . '〈' . $d->title . '〉',
                    'author' => $d->user,
                    'at' => $d->created_at,
                    'text' => \Illuminate\Support\Str::of($d->body)->squish()->limit(200, '…'),
                    'link' => $d->visibility === 'public' ? route('diaries.show', $d) : null,
                    'private' => $d->visibility === 'private',
                    'hidden' => $d->isHidden(),
                    'action' => fn (string $op) => route('admin.content.diary', [$d, $op]),
                ])
            @endforeach
        </ol>
    @endif
</section>
@endif

@if ($type === 'all' || $type === 'comment')
<section aria-labelledby="content-comments-title">
    <h2 id="content-comments-title">留言</h2>
    <p class="meta">{{ $comments->count() }} 則@if ($comments->count() >= $limit)（只列最新 {{ $limit }} 則，請加條件縮小範圍）@endif</p>
    @if ($comments->isEmpty())
        <p>沒有符合的留言。</p>
    @else
        <ol class="report-list">
            @foreach ($comments as $c)
                @include('admin.partials.content-item', [
                    'anchor' => 'c' . $c->id,
                    'heading' => '留言（在〈' . ($c->diary?->title ?? '') . '〉）',
                    'author' => $c->user,
                    'at' => $c->created_at,
                    'text' => $c->body,
                    'link' => $c->diary ? route('diaries.show', $c->diary) . '#comment-' . $c->id : null,
                    'private' => false,
                    'hidden' => $c->isHidden(),
                    'action' => fn (string $op) => route('admin.content.comment', [$c, $op]),
                ])
            @endforeach
        </ol>
    @endif
</section>
@endif
@endsection
