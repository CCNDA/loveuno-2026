@extends('layouts.app')

@section('title', '心情日記牆')
@section('main_class', 'wrap wrap-wide')
{{-- 重新整理回頁首、上一頁保留原位（公測回饋 12/24）：要在 <head> 同步跑，不加 defer --}}
@push('head')<script src="{{ asset('js/wall-reload-top.js') }}?v={{ $appVersion }}"></script>@endpush

@section('content')
{{-- 照設計稿 Figma 首頁（電腦版 Index 6:6038、手機版 Index - Mobile 216:8236；熊叔叔 2026-11-05 TG「有照著 figma 走嗎」→ A）：
     電腦版兩欄——左：好友推薦、心情日記牆；右：特殊節日、歡迎新朋友、廣告（300×250）。
     手機版一欄：好友推薦、特殊節日、心情日記牆、廣告、歡迎新朋友（右欄 display: contents，用 order 排）。
     篩選（全部人／只看朋友 × 心情日記／代禱事項兩顆開關）設計稿沒有，熊叔叔 11/5 要的，放在標題下面一列小按鈕。 --}}
<h1 class="visually-hidden">心情日記牆</h1>
@if ($pendingDates > 0)
    <p class="notice"><a href="{{ route('meetups.index') }}">您有 {{ $pendingDates }} 個約會邀請等您回覆，去看看 →</a></p>
@endif
@if ($newGifts > 0)
    <p class="notice"><a href="{{ route('gifts.index') }}">您收到 {{ $newGifts }} 份新禮物，去看看 →</a></p>
@endif

<div class="home-grid">
    <section aria-labelledby="suggest-title" class="card home-suggest">
        {{-- 2026-11-30 熊叔叔 TG：標題旁加「認識更多」直接到認識朋友頁（手機沒打開選單也進得去） --}}
        <div class="wall-head suggest-head">
            <h2 id="suggest-title">好友推薦</h2>
            <a class="suggest-more" href="{{ route('members.index') }}">認識更多<span class="visually-hidden">朋友</span></a>
        </div>
        @if ($suggestions->isEmpty())
            <p class="hint">目前沒有符合您<a href="{{ route('center.preferences') }}">交友條件</a>的會員，可以把條件放寬一點。</p>
        @else
            <ul class="suggest-row">
                @foreach ($suggestions as $s)
                    <li>
                        <a href="{{ route('members.show', $s) }}" class="suggest-item">
                            @include('partials.avatar', ['user' => $s])
                            <span class="suggest-name">{{ $s->name }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section aria-labelledby="wall-title" class="card home-wall">
        <div class="wall-head">
            <h2 id="wall-title">心情日記牆</h2>
            {{-- 圖示＋文字，跟個人檔案頁的「檢舉／封鎖」（.rel-actions）同一種呈現，不用底線文字連結（熊叔叔 2026-12-02）。
                 圖示用站上本來就代表這兩件事的：寫（底部選單的筆）、代禱（阿們按鈕的禱告手）。
                 字用短的「寫日記／寫代禱」（熊叔叔 2026-12-05：手機上標題才不會被擠到換行）。 --}}
            <ul class="rel-actions wall-write">
                <li><a href="{{ route('diaries.create') }}" data-write-dialog="0"><img src="{{ asset('images/brand/nav-write.svg') }}" alt="" width="20" height="20"><span>寫日記</span></a></li>
                <li><a href="{{ route('diaries.create', ['kind' => 'prayer']) }}" data-write-dialog="1"><img src="{{ asset('images/brand/pray.svg') }}?v={{ $appVersion }}" alt="" width="20" height="20"><span>寫代禱</span></a></li>
            </ul>
        </div>
        @php
            // 兩組篩選互相保留：換「看誰的」時，「看哪一種」不變
            $wallLink = fn (array $change) => route('home', array_filter(array_merge(
                ['scope' => $scope === 'friends' ? 'friends' : null, 'kind' => $kind === 'all' ? null : $kind], $change)));
            $kindLabel = ['all' => '日記', 'diary' => '心情日記', 'prayer' => '代禱事項'][$kind];
        @endphp
        <div class="wall-filters">
            <nav aria-label="心情日記牆：看誰的">
                <ul class="chip-group">
                    <li><a href="{{ $wallLink(['scope' => null]) }}" @if ($scope === 'all') aria-current="page" @endif>全部人</a></li>
                    <li><a href="{{ $wallLink(['scope' => 'friends']) }}" @if ($scope === 'friends') aria-current="page" @endif>只看朋友</a></li>
                </ul>
            </nav>
            <nav aria-label="心情日記牆：看哪一種">
                <ul class="chip-group">
                    {{-- 2026-12-15 會議（寒軒「全部人」「全部」同畫面看不懂；熊叔叔「不要秀全部…兩個都是深色…點一下就可以取消」）：
                         兩顆都亮＝全部；點亮著的那顆就取消、只看另一種；只剩一顆亮時那顆不能再取消，點另一顆回到兩種都看 --}}
                    @foreach (['diary' => ['心情日記', 'prayer'], 'prayer' => ['代禱事項', 'diary']] as $k => [$label, $other])
                        @php($on = $kind === 'all' || $kind === $k)
                        @if ($on && $kind === $k)
                            <li><span class="chip-on" aria-current="page">{{ $label }}<span class="visually-hidden">（已選）</span></span></li>
                        @else
                            <li><a href="{{ $wallLink(['kind' => $on ? $other : null]) }}"@if ($on) class="chip-on"@endif>{{ $label }}<span class="visually-hidden">{{ $on ? '（已選，點一下取消）' : '（點一下加進來）' }}</span></a></li>
                        @endif
                    @endforeach
                </ul>
            </nav>
        </div>
        @if ($diaries->isEmpty())
            <p class="wall-empty">{{ $scope === 'friends' ? '朋友們還沒有' . $kindLabel . '。' : '還沒有' . $kindLabel . '，寫第一篇吧。' }}</p>
        @else
            <ol class="wall-list">
                @include('partials.wall-items')
            </ol>
            @include('partials.wall-more')
        @endif
    </section>

    <div class="home-side">
        @include('partials.occasions')
        @include('partials.welcome-new')
        {{-- 廣告都放右欄最下面（熊叔叔 12/1「右邊都在下方好了，廣告不要干擾主要功能」） --}}
        @include('partials.ad-slot', ['unit' => config('loveuno.gam.units.0')])
        @include('partials.ad-slot', ['unit' => config('loveuno.gam.units.1')])
    </div>
</div>

<p class="visually-hidden" aria-live="polite" id="wall-status"></p>
<script src="{{ asset('js/wall-scroll.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/wall-expand.js') }}?v={{ $appVersion }}" defer></script>
@if (config('loveuno.gam.enabled'))
<script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js" crossorigin="anonymous"></script>
<script src="{{ asset('js/ads.js') }}?v={{ $appVersion }}" defer></script>
@endif

{{-- 設計稿電腦版右下角浮動的寫心情日記按鈕（手機版用底部選單的「寫心情日記」，所以 640px 以下不顯示） --}}
{{-- 到頁尾（熊叔叔 12/12「動態牆按不到頁尾」選乙）：捲過第一個畫面才出現；按了停自動載入、捲到頁尾（js/wall-scroll.js） --}}
<button type="button" class="wall-jump" data-wall-jump hidden><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11"/><path d="M7 10.5l5 5 5-5"/><path d="M6 20h12"/></svg><span>到頁尾</span></button>
<a class="fab-write" href="{{ route('diaries.create') }}" data-write-dialog="0"><img src="{{ asset('images/brand/nav-write.svg') }}" alt="" width="28" height="28"><span class="visually-hidden">寫心情日記</span></a>

{{-- 寫心情日記對話框（設計稿 235:8504「心情日記 / 需要代禱」） --}}
@php($draft = new \App\Models\Diary(['visibility' => 'public', 'is_prayer' => false]))
@php($wDrafts = \App\Models\DiaryDraft::query()->where('user_id', auth()->id())->today()->get()->keyBy('kind')
    ->map(fn ($d) => ['title' => $d->title, 'body' => (string) $d->body, 'visibility' => $d->visibility, 'time' => $d->updated_at->format('H:i')]))
<dialog id="write-dialog" class="write-dialog" aria-labelledby="write-dialog-title" data-drafts="{{ $wDrafts->toJson(JSON_UNESCAPED_UNICODE) }}">
    <div class="write-dialog-head">
        <h2 id="write-dialog-title">心情日記 / 需要代禱</h2>
        <button type="button" class="dialog-close" data-close><span aria-hidden="true">×</span><span class="visually-hidden">關閉</span></button>
    </div>
    <form method="POST" action="{{ route('diaries.store') }}" class="diary-form" enctype="multipart/form-data" novalidate
          data-autosave="{{ route('diaries.draft.patch') }}" data-autosave-whole data-autosave-keep-submit data-autosave-saved="草稿已自動存好" data-autosave-delay="3000" data-autosave-quiet="w-draft-status">
        @csrf
        <input type="hidden" name="draft_token" value="{{ \Illuminate\Support\Str::random(32) }}">
        <p class="hint draft-hint" id="w-draft-note">寫到一半會自動存成草稿（照片不會存），只留到今天半夜 12 點。</p>
        @include('diaries.partials.form-fields', ['diary' => $draft, 'px' => 'w-'])
        @include('diaries.partials.visibility-field', ['diary' => $draft, 'px' => 'w-'])
        {{-- 設計稿「預覽」：在這裡看一下排起來的樣子，不會存 --}}
        <section class="write-preview" id="write-preview" hidden aria-labelledby="write-preview-title">
            <h3 id="write-preview-title">預覽</h3>
            <p class="write-preview-tag"></p>
            <p class="write-preview-heading"></p>
            <p class="write-preview-body"></p>
            <img class="write-preview-img" alt="" hidden>
        </section>
        <p id="w-draft-status" class="hint draft-status" hidden></p>
        <p class="write-dialog-actions"><button type="button" class="pill-link write-preview-btn" aria-controls="write-preview" aria-expanded="false" hidden>預覽</button> <button type="submit" class="button pill-submit">發佈</button></p>
    </form>
</dialog>
{{-- 牆上每篇日記的快速留言共用一個表情面板 --}}
@include('partials.emoji-panel-shared')
<script src="{{ asset('js/write-dialog.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/emoji-picker.js') }}?v={{ $appVersion }}" defer></script>
@endsection
