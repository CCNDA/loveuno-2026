@extends('layouts.app')

@section('title', '聯絡我們的來信')

@section('content')
<h1>聯絡我們的來信</h1>
<p class="meta">信也會寄到 {{ config('loveuno.contact_email') }}；這裡是備份。可以直接在這裡回信（從愛諾園寄出，對方看不到您自己的信箱），回了信就算處理過了；不用回的按「標成處理過了」。</p>
<section aria-labelledby="open-title">
    <h2 id="open-title">還沒處理（{{ $open->count() }}）</h2>
    @forelse ($open as $m)
        <article class="report-item" aria-labelledby="c-{{ $m->id }}">
            <h3 id="c-{{ $m->id }}">第 {{ $m->id }} 封：{{ $m->subjectLabel() }}</h3>
            <dl class="report-meta">
                <dt>姓名</dt><dd>{{ $m->name }}</dd>
                <dt>Email</dt><dd>{{ $m->email }}</dd>
                <dt>會員</dt><dd>@if ($m->user_id)<a href="{{ route('members.show', $m->user_id) }}">#{{ $m->user_id }}</a>@else（沒有登入）@endif</dd>
                <dt>時間</dt><dd>{{ $m->created_at->shown()->format('Y/n/j H:i') }}</dd>
            </dl>
            <p class="prose">{!! nl2br(e($m->body)) !!}</p>
            <form method="POST" action="{{ route('admin.contacts.reply', $m) }}" class="feedback-reply-form">
                @csrf
                <input type="hidden" name="reply_for" value="{{ $m->id }}">
                <label for="reply-{{ $m->id }}">回信（寄 Email 到 {{ $m->email }}）</label>
                <textarea id="reply-{{ $m->id }}" name="reply" rows="4" maxlength="1000" required>{{ (string) old('reply_for') === (string) $m->id && is_string(old('reply')) ? old('reply') : '' }}</textarea>
                <button type="submit" class="button button-secondary">寄出回信<span class="visually-hidden">（第 {{ $m->id }} 封）</span></button>
            </form>
            <form method="POST" action="{{ route('admin.contacts.handle', $m) }}">
                @csrf
                <button type="submit" class="button">標成處理過了<span class="visually-hidden">（第 {{ $m->id }} 封）</span></button>
            </form>
        </article>
    @empty
        <p>目前沒有要處理的來信。</p>
    @endforelse
</section>
<section aria-labelledby="done-title">
    <h2 id="done-title">最近處理過的</h2>
    <ul class="plain-list">
        @foreach ($done as $m)
            <li>
                第 {{ $m->id }} 封 {{ $m->subjectLabel() }}・{{ $m->name }}・{{ $m->handled_at->shown()->format('Y/n/j') }}
                @if ($m->replied_at)
                    <div class="feedback-reply">
                        <p class="meta">{{ $m->replier?->name ?? '（已移除的管理員）' }} 在 {{ $m->replied_at->shown()->format('Y/n/j H:i') }} 回信了：</p>
                        <p class="prose">{!! nl2br(e($m->reply_body)) !!}</p>
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</section>
@endsection
