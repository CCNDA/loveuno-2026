@extends('layouts.app')

@section('title', \App\Support\LuEmoji::plain($diary->title))

@section('content')
<script src="{{ asset('js/owner-menu.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/emoji-picker.js') }}?v={{ $appVersion }}" defer></script>
{{-- 剛存好的那一次：確認卡片（跟「聯絡單已送出」同一種 .sent-card），告訴他存好了、誰看得到、接下來可以去哪。
     公測回饋 2026-12-04「日記的儲存網頁顯示太過平凡」；重新整理就不再出現 --}}
@if (session('diary_saved'))
<section class="sent-card diary-saved" role="status" aria-labelledby="diary-saved-title" tabindex="-1" id="diary-saved">
    <h2 id="diary-saved-title">@include('partials.icon', ['name' => 'check'])<span>{{ ($diary->is_prayer ? '代禱事項' : '日記') . (session('diary_saved') === 'updated' ? '改好了' : '發表了') }}</span></h2>
    <p>@if ($diary->visibility === 'private')這一篇只有您自己看得到。@else看得到這一篇的會員，現在可以在日記牆讀到它了。@endif</p>
    <p class="contact-buttons"><a class="button" href="{{ route('home') }}">去日記牆看看</a> <a class="button button-light" href="{{ route('diaries.create', $diary->is_prayer ? ['kind' => 'prayer'] : []) }}">再寫一篇</a></p>
</section>
@endif
{{-- 單篇日記用跟日記牆一樣的卡片（.wall-card：頭像、名字、日期在上，白底圓角），不再是一路排下來的純文字 --}}
{{-- 有照片的版面：直式、正方形在電腦上照片在左，標題和內文在右，內文比照片長就繞到照片下面排滿（熊叔叔 2027-01-02 選甲「文字繞過照片」）；
     橫式和手機照片在最上面（2027-01-01「照這樣改」）。照片寫在標題前面，文字才繞得過去，順序也跟畫面看到的一樣；排法在 app.css 的 .photo-side／.photo-top --}}
<article class="diary wall-card diary-single{{ $photo ? ' has-photo photo-' . $photo['layout'] : '' }}" id="d{{ $diary->id }}">
    <header class="wall-card-head">
        @include('partials.avatar', ['user' => $diary->user])
        <div>
            <p class="wall-author">@include('partials.member-name', ['u' => $diary->user])</p>
            <p class="meta">
                <time datetime="{{ $diary->published_on->toDateString() }}">{{ $diary->published_on->format('Y 年 n 月 j 日') }}</time>
                ・<span class="tag {{ $diary->is_prayer ? 'tag-prayer' : 'tag-diary' }}">{{ $diary->is_prayer ? '代禱事項' : '心情日記' }}</span>
                @if ($diary->visibility === 'private')・<span class="tag">只有自己看得到</span>@endif
                @if ($diary->isHidden())・<span class="tag tag-hidden">管理員已隱藏，別人看不到</span>@endif
            </p>
        </div>
        @if ($diary->isOwnedBy(auth()->user()))
            {{-- 熊叔叔 12/12 TG「變成齒輪按下去有 修改 刪除 只能自己看，放在右上角」（取代 12/11 的右上「修改」＋卡片下面的修改／刪掉）。
                 用 <details>：沒有 JS 也能開關；js/owner-menu.js 補上點外面、按 Esc 關 --}}
            @php($kindName = $diary->is_prayer ? '代禱事項' : '日記')
            <details class="owner-menu">
                {{-- 熊叔叔 12/12「跟為你禱告和留言同樣風格」：白底細框、裡面是圓底白色圖示（同 pray.svg／comment.svg；12/12 圓底改深 #A86F55，白線對比 4.1） --}}
                <summary class="owner-menu-btn" title="修改、刪除"><img src="{{ asset('images/brand/gear-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span class="visually-hidden">這篇{{ $kindName }}的設定（修改、刪除）</span></summary>
                <ul class="owner-menu-panel">
                    <li><a href="{{ route('diaries.edit', $diary) }}"><img src="{{ asset('images/brand/edit-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>修改<span class="visually-hidden">這篇{{ $kindName }}</span></span></a></li>
                    <li><a href="{{ route('diaries.delete', $diary) }}"><img src="{{ asset('images/brand/trash-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>刪除<span class="visually-hidden">這篇{{ $kindName }}</span></span></a></li>
                </ul>
            </details>
        @endif
    </header>
    @if ($photo)
        {{-- 頁面上放縮小版（s=m），點了另開原圖。照片在左邊時先寫好照片會有多寬（最高 640px 換算，不取整數：很細長的照片取整數會變寬、變高），照片還沒載完文字就排在對的位置，不會載完才往右跳 --}}
        <a class="diary-image-link"@if ($photo['layout'] === 'side') style="--photo-w: {{ round(min($photo['width'], 640 * $photo['width'] / $photo['height']), 3) }}px"@endif href="{{ \App\Support\PhotoUrl::diary($diary, auth()->user(), false) }}" data-zoom-href>
            <img class="diary-image" src="{{ $photo['url'] }}" @if ($photo['width']) width="{{ $photo['width'] }}" height="{{ $photo['height'] }}" @endif
                 alt="{{ $diary->user->name }} 這篇日記附的照片（點了放大看原圖）">
        </a>
    @endif
    <h1>{{ \App\Support\LuEmoji::title($diary->title) }}</h1>
    <div class="diary-body">{!! nl2br(\App\Support\LuEmoji::rich($diary->body)) !!}</div>
    @include('diaries.partials.interact', ['d' => $diary, 'from' => 'show'])
</article>

{{-- 自己的日記：修改、刪除在卡片右上的齒輪（熊叔叔 12/12）；別人的：檢舉（熊叔叔 12/1「檢舉和刪除是不同角度」「自己和他人」） --}}
@auth
@unless ($diary->isOwnedBy(auth()->user()))
    {{-- 2026-11-28 小芯：日記頁加檢舉入口（熊叔叔 11/17 乙；檢測表 1-34）。檢舉的對象是作者，表單會先帶好這篇日記的網址 --}}
    <ul class="rel-actions"><li><a href="{{ route('reports.create', ['user' => $diary->user, 'diary' => $diary->id]) }}"><img class="badge-icon" src="{{ asset('images/brand/flag-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>檢舉這篇日記</span></a></li></ul>
@endunless
@endauth

@if ($amens !== null)
{{-- 只有作者看得到：誰按了阿們／為你禱告（熊叔叔 2026-12-05）。日記卡片上阿們那顆（自己的日記）會連到這裡 --}}
<section aria-labelledby="amens-title" class="amens" id="amens" tabindex="-1">
    <h2 id="amens-title">{{ $diary->is_prayer ? '為你禱告的人' : '說阿們的人' }}（{{ $diary->amens_count }}）</h2>
    @if ($amens->isEmpty())
        <p class="hint">還沒有人{{ $diary->is_prayer ? '按「為你禱告」' : '按「阿們」' }}。</p>
    @else
        <ul class="amen-list">
            @foreach ($amens as $a)
                <li>@if ($a->user->profileOpenTo(auth()->user()))<a href="{{ route('members.show', $a->user) }}">@include('partials.avatar', ['user' => $a->user, 'size' => 'sm'])<span>{{ $a->user->name }}</span></a>@else<span class="member-closed">@include('partials.avatar', ['user' => $a->user, 'size' => 'sm'])<span>{{ $a->user->name }}</span></span>@endif</li>
            @endforeach
        </ul>
        <p class="hint">這份名單只有您自己看得到。</p>
    @endif
</section>
@endif

<section aria-labelledby="comments-title" class="comments">
    <h2 id="comments-title" tabindex="-1">留言（{{ $comments->count() }}）</h2>

    @if ($diary->commentableBy(auth()->user()))
    <form method="POST" action="{{ route('diaries.comments.store', $diary) }}" class="form comment-form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '留言還沒送出'])
        <div class="field">
            <label for="body">寫留言</label>
            <p id="body-hint" class="hint">500 字以內。看得到這篇日記的會員都看得到留言。</p>
            <textarea id="body" name="body" rows="3" maxlength="500" required
                      aria-describedby="body-hint @error('body') body-error @enderror"
                      @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
            @error('body')<p id="body-error" class="field-error">{{ $message }}</p>@enderror
            @include('partials.emoji-picker', ['for' => 'body'])
        </div>
        <button type="submit" class="button">送出留言</button>
    </form>
    @else
    <p class="hint">成為 {{ $diary->user->name }} 的朋友以後才能留言。</p>
    @endif

    @if ($comments->isEmpty())
        <p>還沒有留言。</p>
    @else
        <ol class="comment-list">
            @foreach ($comments as $c)
                <li class="comment-item" id="comment-{{ $c->id }}">
                    @include('partials.avatar', ['user' => $c->user, 'size' => 'sm'])
                    <div class="comment-main">
                        <p class="comment-head">
                            @include('partials.member-name', ['u' => $c->user])
                            <time class="meta" datetime="{{ $c->created_at->toIso8601String() }}">{{ $c->ago() }}</time>
                            @if ($c->isHidden())<span class="tag tag-hidden">管理員已隱藏，別人看不到</span>@endif
                        </p>
                        <p class="comment-body">{!! nl2br(\App\Support\LuEmoji::rich($c->body)) !!}</p>
                        @if ($c->deletableBy(auth()->user()))
                            <form method="POST" action="{{ route('diaries.comments.destroy', [$diary, $c]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="icon-action"><img class="badge-icon" src="{{ asset('images/brand/trash-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>刪掉這則留言</span><span class="visually-hidden" data-no-ui-terms>（{{ $c->user->name }}：{{ \Illuminate\Support\Str::limit(\App\Support\LuEmoji::plain($c->body), 20) }}）</span></button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
</section>

<p><a class="back-link" href="{{ route('home') }}">@include('partials.icon', ['name' => 'back'])<span>回心情日記牆</span></a></p>
@endsection
