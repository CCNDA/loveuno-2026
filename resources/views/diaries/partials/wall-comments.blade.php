{{-- 心情日記牆卡片上的留言（設計稿 DiaryWall 的 CommentZone；熊叔叔 10/29「2照設計」）。
     $d->comments 由 HomeController 載入（已排除封鎖對象，舊的在前）。熊叔叔 12/2：留言預設收起，卡片上的「留言 N」是開關（11/6 原本是先顯示最新 2 則＋「更多」）。 --}}
@php
    $bag = $errors->getBag('comment' . $d->id);
@endphp
<div class="wall-comments">
    @if ($d->commentableBy(auth()->user()))
    <form method="POST" action="{{ route('diaries.comments.store', $d) }}" class="wall-comment-form" novalidate>
        @csrf
        {{-- $from：wall（心情日記牆，預設）或 member（會員頁的心情日記分頁）；送出後回原來那一頁 --}}
        <input type="hidden" name="from" value="{{ ($from ?? 'wall') === 'member' ? 'member' : 'wall' }}">
        @if (($from ?? 'wall') === 'member')@if (($page ?? 1) > 1)<input type="hidden" name="page" value="{{ $page }}">@endif @else @include('diaries.partials.wall-filter-inputs')@endif
        <label for="comment-body-{{ $d->id }}" class="visually-hidden">留言給〈{{ \App\Support\LuEmoji::plain($d->title) }}〉</label>
        <input id="comment-body-{{ $d->id }}" name="body" type="text" maxlength="500" placeholder="請輸入留言" required
               value="{{ $bag->any() ? old('body') : '' }}"
               @if ($bag->has('body')) aria-invalid="true" aria-describedby="comment-error-{{ $d->id }}" @endif>
        {{-- 表情鈕：整頁共用一個面板（partials/emoji-panel-shared），按了把面板搬到這個表單下面；沒 JS 不出現（.lu-emoji-js） --}}
        <button type="button" class="emoji-toggle-mini" data-emoji-target="comment-body-{{ $d->id }}" aria-controls="emoji-shared" aria-expanded="false"><img src="{{ \App\Support\LuEmoji::src('char', 'happy') }}" alt="" width="28" height="28" loading="lazy"><span class="visually-hidden" data-no-ui-terms>表情：留言給〈{{ \App\Support\LuEmoji::plain($d->title) }}〉</span></button>
        <button type="submit" class="icon-button"><img src="{{ asset('images/brand/return.svg') }}" alt="送出留言" width="36" height="36"></button>
    </form>
    @if ($bag->has('body'))<p id="comment-error-{{ $d->id }}" class="field-error" role="alert">{{ $bag->first('body') }}</p>@endif
    @else
    <p class="hint">成為 {{ $d->user->name }} 的朋友以後才能留言。</p>
    @endif

    {{-- 留言預設收起來；卡片上那顆「留言 N」就是開關：按一下展開、再按一下收起（熊叔叔 2026-12-02「留言本身就是一個按鈕才對」）。
         開關在 diaries/partials/interact（data-comments-toggle），動作在 public/js/wall-expand.js。
         沒有 JS 時那顆是連到單篇日記頁的連結，照樣看得到留言。剛留言被擋（有錯誤）時保持展開。 --}}
    @if ($d->comments->isNotEmpty())
        <div id="wall-comments-list-{{ $d->id }}" class="comment-all" @unless ($bag->has('body') || (int) session('comments_open') === $d->id) hidden @endunless>
            <ol class="comment-list">
                @foreach ($d->comments as $c)
                    <li class="comment-item">
                        @include('partials.avatar', ['user' => $c->user, 'size' => 'sm'])
                        <div class="comment-main">
                            <div class="comment-bubble">
                                <p class="comment-head">@include('partials.member-name', ['u' => $c->user]) @if ($c->isHidden())<span class="tag tag-hidden">管理員已隱藏，別人看不到</span>@endif</p>
                                <p class="comment-body">{!! nl2br(\App\Support\LuEmoji::rich($c->body)) !!}</p>
                            </div>
                            <time class="comment-time" datetime="{{ $c->created_at->toIso8601String() }}">{{ $c->ago() }}</time>
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
</div>
