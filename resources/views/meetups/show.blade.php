@extends('layouts.app')

@section('title', '約會')

@section('content')
@php($other = $m->otherThan($me))
{{-- 熊叔叔 12/15 TG：不要只有文字的連結，至少加 icon → 跟紙條、禮物頁一樣用 back-link＋返回圖示 --}}
<p class="meta"><a class="back-link" href="{{ route('meetups.index') }}">@include('partials.icon', ['name' => 'back'])<span>回我的約會</span></a></p>
<h1>{{ $isRecipient ? ($other?->name ?? '已註銷會員') . ' 邀請您約會' : '您邀請 ' . ($other?->name ?? '已註銷會員') . ' 約會' }}</h1>
<p><span class="tag">{{ $m->stateLabel() }}</span></p>
<dl class="profile">
    <div><dt>日期</dt><dd>{{ $m->meet_on->format('Y/n/j') }}（{{ ['日', '一', '二', '三', '四', '五', '六'][$m->meet_on->dayOfWeek] }}）</dd></div>
    <div><dt>時間</dt><dd>{{ $m->meet_time }}</dd></div>
    <div><dt>地點</dt><dd>{{ $m->place }}</dd></div>
    <div><dt>活動類型</dt><dd>{{ \App\Models\Meetup::ACTIVITIES[$m->activity] ?? $m->activity }}</dd></div>
    <div><dt>邀請對象</dt><dd>{{ \App\Models\Meetup::COMPANY[$m->company] ?? $m->company }}</dd></div>
    @if ($m->message)<div><dt>想說的話</dt><dd class="prose">{!! nl2br(e($m->message)) !!}</dd></div>@endif
    @if ($m->reply)<div><dt>{{ $m->status === 'declined' ? '婉拒時說的話' : '接受時說的話' }}</dt><dd class="prose">{!! nl2br(e($m->reply)) !!}</dd></div>@endif
    @if ($m->closing_note)<div><dt>{{ ['cancelled' => '取消的原因', 'attended' => '約會感言', 'absent' => '沒有參加的原因'][$m->status] ?? '說明' }}</dt><dd class="prose">{!! nl2br(e($m->closing_note)) !!}</dd></div>@endif
</dl>

@php($state = $m->state())
@if ($isRecipient && $state === 'pending')
    <form method="POST" action="{{ route('meetups.respond', $m) }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '還沒有回覆'])
        <div class="field">
            <label for="reply">想對 {{ $other?->name }} 說的話<span class="hint">（可以不寫）</span></label>
            <textarea id="reply" name="reply" rows="4" maxlength="500" @error('reply') aria-invalid="true" aria-describedby="reply-error" @enderror>{{ old('reply') }}</textarea>
            @error('reply')<p id="reply-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <div id="decision" tabindex="-1" class="review-actions">
            <button type="submit" name="decision" value="decline" class="button button-secondary">不參加</button>
            <button type="submit" name="decision" value="accept" class="button">參加</button>
        </div>
    </form>
@elseif ($state === 'accepted')
    <form method="POST" action="{{ route('meetups.cancel', $m) }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '還沒有取消'])
        <div class="field">
            <label for="closing_note">要取消的話，請寫原因</label>
            <textarea id="closing_note" name="closing_note" rows="3" maxlength="500" required @error('closing_note') aria-invalid="true" aria-describedby="closing_note-error" @enderror>{{ old('closing_note') }}</textarea>
            @error('closing_note')<p id="closing_note-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="button button-secondary">取消約會</button>
    </form>
@elseif ($isRecipient && $state === 'past')
    <form method="POST" action="{{ route('meetups.attend', $m) }}" class="form" novalidate>
        @csrf
        @include('partials.errors', ['title' => '還沒有確認'])
        <div class="field">
            <label for="closing_note">約會感言，或沒有參加的原因</label>
            <textarea id="closing_note" name="closing_note" rows="4" maxlength="500" required @error('closing_note') aria-invalid="true" aria-describedby="closing_note-error" @enderror>{{ old('closing_note') }}</textarea>
            @error('closing_note')<p id="closing_note-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <div id="attended" tabindex="-1" class="review-actions">
            <button type="submit" name="attended" value="yes" class="button">已參加</button>
            <button type="submit" name="attended" value="no" class="button button-secondary">沒有參加</button>
        </div>
    </form>
@elseif (! $isRecipient && $state === 'past')
    <p>約會日過了，等 {{ $other?->name }} 確認有沒有參加。</p>
@endif
@if ($other)
    <p><a class="button button-light" href="{{ route('notes.show', $other) }}">傳紙條給 {{ $other->name }}</a></p>
@endif

{{-- 約會留言板（舊站「關於本約會的留言」；熊叔叔 12/9）：雙方都能留、任何狀態都能留，新的在前。外觀借用紙條討論串 --}}
<section class="notes-thread meetup-board" id="meetup-board" aria-labelledby="meetup-board-title">
    <h2 id="meetup-board-title">關於這次約會的留言</h2>
    <form method="POST" action="{{ route('meetups.messages.store', $m) }}" class="form note-form" novalidate>
        @csrf
        @include('partials.errors', ['errors' => $errors->board, 'title' => '留言沒有送出', 'fieldPrefix' => 'board-'])
        <div class="field">
            <label for="board-body">留言給 {{ $other?->name ?? '對方' }}</label>
            <p id="board-body-hint" class="hint">最多 1000 字，你們兩位都看得到。要改時間、地點或取消，也可以在這裡先說。</p>
            <textarea id="board-body" name="body" rows="3" maxlength="1000" required data-count
                      aria-describedby="{{ trim('board-body-hint board-body-count' . ($errors->board->has('body') ? ' board-body-error' : '')) }}"
                      @if ($errors->board->has('body')) aria-invalid="true" @endif>{{ $errors->board->any() ? old('body') : '' }}</textarea>
            <p id="board-body-count" class="char-count" aria-live="off"><span>{{ $errors->board->any() ? mb_strlen(old('body', '')) : 0 }}</span>/1000</p>
            @if ($errors->board->has('body'))<p id="board-body-error" class="field-error">{{ $errors->board->first('body') }}</p>@endif
        </div>
        <button type="submit" class="button note-send">送出留言</button>
    </form>

    @if ($messages->isEmpty())
        <p class="hint">目前還沒有留言。</p>
    @else
        {{-- 12/11 熊叔叔 TG「約會的留言也需要調整呈現方式」：跟紙條串一樣畫成貼上去的小紙條（樣式在 app.css .note-paper），
             署名在 HTML 裡排在內文前面（報讀先聽到是誰），畫面上排到右下。 --}}
        <ol class="note-list note-paper">
            @foreach ($messages as $msg)
                @php($mine = $msg->user_id === (int) $me->id)
                @php($long = mb_strlen($msg->body) > 120 || substr_count($msg->body, "\n") >= 4)
                <li class="note {{ $mine ? 'note-mine' : 'note-theirs' }}{{ $long ? ' note-long' : '' }}" id="meetup-msg-{{ $msg->id }}">
                    <div class="note-sign">
                        @if ($mine)
                            @include('partials.avatar', ['user' => $me, 'size' => 'sm'])
                            <p class="note-who">我<span class="visually-hidden">留言：</span></p>
                        @else
                            @if ($msg->user->profileOpenTo(auth()->user()))
                            <a class="note-person" href="{{ route('members.show', $msg->user) }}" title="看 {{ $msg->user->name }} 的檔案">
                                @include('partials.avatar', ['user' => $msg->user, 'size' => 'sm'])
                                <span class="note-who">{{ $msg->user->name }}<span class="visually-hidden">（看檔案）留言：</span></span>
                            </a>
                            @else
                            <span class="note-person member-closed">
                                @include('partials.avatar', ['user' => $msg->user, 'size' => 'sm'])
                                <span class="note-who">{{ $msg->user->name }}<span class="visually-hidden">留言：</span></span>
                            </span>
                            @endif
                        @endif
                        <p class="note-time">@include('partials.paper-when', ['at' => $msg->created_at])</p>
                    </div>
                    <div class="note-body">{!! nl2br(e($msg->body)) !!}</div>
                </li>
            @endforeach
        </ol>
        {{ $messages->links('partials.pagination') }}
    @endif
</section>
<script src="{{ asset('js/char-count.js') }}?v={{ $appVersion }}" defer></script>
@endsection
