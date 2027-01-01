@extends('layouts.app')

@section('title', $root ? $root->displayTitle() . '｜傳紙條' : ($other ? '傳紙條給 ' . $other->name : '傳紙條'))

@section('main_class', 'wrap wrap-wide')

@section('content')
<h1>傳紙條</h1>
{{-- 設計稿 402:13701「情書」樣式（熊叔叔 11/6 決定）：左邊清單（可勾選刪除）、右邊紙條（對方藍灰、自己蜜桃）、珊瑚色送出鈕。
     12/2 熊叔叔「紙條應該要類似討論串 新議題和回覆是要切開」：左邊一列＝一個主題；右邊＝一個主題（主題那一張＋回覆），
     或和某一位的主題清單＋寫新紙條。 --}}

<div class="notes-layout @if($other) has-thread @endif">
    <section class="notes-threads" aria-labelledby="threads-title">
        @php($unreadTotal = $threads->sum('unread'))
        <form method="POST" action="{{ route('notes.destroy') }}" id="letters-form" data-confirm="要刪除勾選的 {n} 個主題嗎？主題和底下的回覆會一起從您這邊刪除，對方還看得到。">
            @csrf
            <h2 id="threads-title" class="letters-head"><img src="{{ asset('images/brand/nav-notes.svg') }}" alt="" width="28" height="28">
                @if ($unreadTotal > 0)<span>您有 <span class="threads-count">{{ $unreadTotal }}</span> 封新紙條未讀</span>@else<span>紙條清單</span>@endif
                @if ($threads->isNotEmpty())
                    <button type="submit" class="letters-del" aria-label="刪除勾選的主題（只刪除您這邊）"><img class="badge-icon" src="{{ asset('images/brand/trash-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"></button>
                @endif
            </h2>
            @if ($threads->isEmpty())
                <p class="hint" style="padding: 12px 14px">還沒有紙條。到「認識朋友」找一位，在他的檔案頁按「傳紙條」。</p>
            @else
                <ul class="letter-list">
                    @foreach ($threads as $t)
                        <li class="letter-item @if($root && $root->id === $t->root->id) is-current @endif">
                            <input type="checkbox" name="threads[]" value="{{ $t->root->id }}" id="del-{{ $t->root->id }}" aria-label="勾選主題：{{ $t->root->displayTitle() }}（{{ $t->mine ? '寄給' : '來自' }} {{ $t->other->name }}）">
                            <a href="{{ route('notes.thread', $t->root) }}" class="letter-link" @if($root && $root->id === $t->root->id) aria-current="page" @endif>
                                <span class="letter-top">
                                    {{-- 頭像是「開這個主題的人」：自己開的放自己（熊叔叔 12/1：原本都放對方，寄出去的看起來像對方寄的） --}}
                                    @include('partials.avatar', ['user' => $t->mine ? auth()->user() : $t->other, 'size' => 'sm'])
                                    <span class="letter-who">{{ $t->mine ? '寄給 ' : '' }}{{ $t->other->name }}@if($t->blocked) <span class="tag">已封鎖</span>@endif</span>
                                    <time class="letter-date" datetime="{{ $t->last->created_at->toIso8601String() }}">{{ $t->last->created_at->shown()->format('Y/m/d') }}</time>
                                    @if ($t->unread > 0)<span class="letter-dot" aria-hidden="true"></span><span class="visually-hidden">（有 {{ $t->unread }} 張未讀）</span>@endif
                                </span>
                                <span class="letter-title">{{ $t->root->displayTitle() }}@if ($t->count > 1)<span class="letter-replies">回覆 {{ $t->count - 1 }}</span>@endif</span>
                                <span class="letter-excerpt">{{ \Illuminate\Support\Str::limit(\App\Support\LuEmoji::plain($t->last->body), 60) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </form>
    </section>

    <section class="notes-thread" aria-labelledby="thread-title">
        @if (! $other)
            <h2 id="thread-title" class="visually-hidden">紙條內容</h2>
            <p class="hint">請在左邊選一張紙條。</p>
        @else
            @if ($root)
                {{-- 一個主題：主題那一張在最上面，回覆排在下面 --}}
                <p class="notes-back"><a class="back-link" href="{{ route('notes.index') }}">@include('partials.icon', ['name' => 'back'])<span>回紙條清單</span></a></p>
                <h2 id="thread-title" class="thread-topic">{{ $root->displayTitle() }}</h2>
                <p class="thread-with">和 @include('partials.member-name', ['u' => $other]) 的往來紙條@if ($notes->count() > 1)・回覆 {{ $notes->count() - 1 }} 則@endif</p>

                {{-- 12/11 熊叔叔 TG「傳紙條這樣的呈現太生硬，沒有情境」→ 選「乙 真的紙條」：每則像一張貼上去的小紙條（膠帶、折角、微歪、信紙橫線），
                     我的在右、對方的在左；名字和時間寫在紙條右下像署名。字多的紙條（熊叔叔「要注意字數多的呈現樣式」）放寬到整行、幾乎不歪，好讀。
                     署名在 HTML 裡排在內文前面（報讀時先聽到是誰寫的），畫面上用 order 排到內文下面。 --}}
                <ol class="note-list note-paper">
                    @foreach ($notes as $n)
                        @php($mine = $n->sender_id === auth()->id())
                        @php($isRoot = $n->id === $root->id)
                        @php($long = mb_strlen($n->body) > 120 || substr_count($n->body, "\n") >= 4)
                        <li class="note {{ $mine ? 'note-mine' : 'note-theirs' }} {{ $isRoot ? 'note-root' : 'note-reply' }}{{ $long ? ' note-long' : '' }}{{ $mine && session('sent_note') === $n->id ? ' note-just-sent' : '' }}" id="note-{{ $n->id }}">
                            @if ($mine && session('sent_note') === $n->id) @include('partials.sent-motion', ['kind' => 'note']) @endif
                            <div class="note-sign">
                                @if ($mine)
                                    @include('partials.avatar', ['user' => auth()->user(), 'size' => 'sm'])
                                    <p class="note-who">我<span class="visually-hidden">寫的{{ $isRoot ? '（第一張）' : '' }}：</span></p>
                                @else
                                    {{-- 頭像＋名字整塊連到對方的檔案（熊叔叔 12/1：有人反映想看是誰時不能直覺點頭像） --}}
                                    @if ($other->profileOpenTo(auth()->user()))
                                    <a class="note-person" href="{{ route('members.show', $other) }}" title="看 {{ $other->name }} 的檔案">
                                        @include('partials.avatar', ['user' => $other, 'size' => 'sm'])
                                        <span class="note-who">{{ $other->name }}<span class="visually-hidden">（看檔案）寫的{{ $isRoot ? '（第一張）' : '' }}：</span></span>
                                    </a>
                                    @else
                                    <span class="note-person member-closed">
                                        @include('partials.avatar', ['user' => $other, 'size' => 'sm'])
                                        <span class="note-who">{{ $other->name }}<span class="visually-hidden">寫的{{ $isRoot ? '（第一張）' : '' }}：</span></span>
                                    </span>
                                    @endif
                                @endif
                                <p class="note-time">@include('partials.paper-when', ['at' => $n->created_at])@if($mine && $n->read_at)<span class="note-read">・已讀</span>@endif</p>
                            </div>
                            <div class="note-body">{{ \App\Support\LuEmoji::html($n->body) }}</div>
                        </li>
                    @endforeach
                </ol>
            @else
                {{-- 和這一位的紙條：主題清單＋寫新紙條 --}}
                <p class="notes-back"><a class="back-link" href="{{ route('notes.index') }}">@include('partials.icon', ['name' => 'back'])<span>回紙條清單</span></a></p>
                <h2 id="thread-title">和 @include('partials.member-name', ['u' => $other]) 的往來紙條</h2>
                @if (($topics ?? collect())->isEmpty())
                    <p class="hint">還沒有紙條，寫第一張吧。</p>
                @else
                    <ul class="topic-list">
                        @foreach ($topics as $t)
                            <li>
                                <a href="{{ route('notes.thread', $t->root) }}">
                                    <span class="topic-title">{{ $t->root->displayTitle() }}@if ($t->unread > 0)<span class="letter-dot" aria-hidden="true"></span><span class="visually-hidden">（有 {{ $t->unread }} 張未讀）</span>@endif</span>
                                    <span class="topic-meta">{{ $t->mine ? '我' : $t->other->name }} 開的主題・{{ $t->count > 1 ? '回覆 ' . ($t->count - 1) . ' 則' : '還沒有回覆' }}・<time datetime="{{ $t->last->created_at->toIso8601String() }}">{{ $t->last->created_at->shown()->format('Y/m/d') }}</time></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endif

            @if ($needGifts ?? false)
            <div class="notice" role="status">
                <p>要先互送禮物成為「普通好友」，才能傳紙條（交友三步驟：送禮物 → 傳紙條 → 約會）。</p>
                <p><a class="button note-send" href="{{ route('gifts.create', $other) }}">送禮物給 {{ $other->name }}</a></p>
            </div>
            @elseif ($readOnly ?? false)
            <p class="notice" role="status">{{ auth()->user()->hasBlocked($other) ? '您已封鎖這位會員' : ($other->deleted_at ? '這位會員已經註銷帳號' : ($other->isVisibleToOthers() ? '這位會員還沒在新版完成認證' : '這位會員暫停了帳號')) }}，這裡只能看以前的紙條，不能再寄。要檢舉的話，這些紙條可以當作證據。</p>
            @elseif ($root)
            {{-- 回覆這個主題：不用標題 --}}
            <form method="POST" action="{{ route('notes.store', $other) }}" class="form note-form" data-note-fly novalidate>
                @csrf
                <input type="hidden" name="thread" value="{{ $root->id }}">
                @include('partials.errors', ['title' => '回覆沒有送出'])
                <div class="field">
                    <label for="body">回覆 {{ $other->name }}</label>
                    <p id="body-hint" class="hint">最多 1000 字。請不要在紙條裡留電話、住址等聯絡方式。</p>
                    <textarea id="body" name="body" rows="4" maxlength="1000" required data-count
                              aria-describedby="{{ trim('body-hint body-count' . ($errors->has('body') ? ' body-error' : '')) }}"
                              @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
                    <p id="body-count" class="char-count" aria-live="off"><span>{{ \App\Support\LuEmoji::length(old('body', '')) }}</span>/1000</p>
                    @include('partials.emoji-picker', ['for' => 'body'])
                    @error('body')<p id="body-error" class="field-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="button note-send">回覆紙條</button>
            </form>
            <ul class="rel-actions note-new-link"><li><a href="{{ route('notes.show', $other) }}#new-note"><img class="badge-icon" src="{{ asset('images/brand/write-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>想聊別的事？寫一張新紙條給 {{ $other->name }}</span></a></li></ul>
            @else
            {{-- 新紙條＝新主題：標題必填 --}}
            <form method="POST" action="{{ route('notes.store', $other) }}" class="form note-form" id="new-note" data-note-fly novalidate>
                @csrf
                <h3 class="note-form-title">寫一張新紙條</h3>
                @include('partials.errors', ['title' => '紙條沒有送出'])
                <div class="field">
                    <label for="title">標題</label>
                    <input id="title" name="title" type="text" maxlength="20" value="{{ old('title') }}" data-count required
                           aria-describedby="title-count @error('title') title-error @enderror" @error('title') aria-invalid="true" @enderror>
                    <p id="title-count" class="char-count" aria-live="off"><span>{{ mb_strlen(old('title', '')) }}</span>/20</p>
                    @error('title')<p id="title-error" class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label for="body">寫給 {{ $other->name }}</label>
                    <p id="body-hint" class="hint">最多 1000 字。請不要在紙條裡留電話、住址等聯絡方式。</p>
                    <textarea id="body" name="body" rows="4" maxlength="1000" required data-count
                              aria-describedby="{{ trim('body-hint body-count' . ($errors->has('body') ? ' body-error' : '')) }}"
                              @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
                    <p id="body-count" class="char-count" aria-live="off"><span>{{ \App\Support\LuEmoji::length(old('body', '')) }}</span>/1000</p>
                    @include('partials.emoji-picker', ['for' => 'body'])
                    @error('body')<p id="body-error" class="field-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="button note-send">送出紙條</button>
            </form>
            @endif
        @endif
    </section>
</div>
<script src="{{ asset('js/char-count.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/emoji-picker.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/letters-delete.js') }}?v={{ $appVersion }}" defer></script>
@endsection
