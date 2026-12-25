{{-- 內容管理的一筆（日記／代禱／留言共用）。$action(op) 給表單網址；錯誤放在這一筆自己的 error bag --}}
@php($bag = $errors->getBag($anchor))
@php($delErr = $bag->any() && old('form') === 'delete')
@php($done = session('content_done'))
<li class="report-item">
    <article aria-labelledby="{{ $anchor }}">
        <h3 id="{{ $anchor }}" tabindex="-1">{!! \App\Support\LuEmoji::images(e($heading)) !!}</h3>
        <dl class="report-meta">
            <dt>作者</dt>
            <dd>@if ($author)<a href="{{ route('admin.members.show', $author) }}">{{ $author->name }}</a>（#{{ $author->id }}）@else（帳號已刪除）@endif</dd>
            <dt>時間</dt>
            <dd><time datetime="{{ $at->toIso8601String() }}">{{ $at->shown()->format('Y/n/j H:i') }}</time></dd>
            <dt>狀態</dt>
            <dd>
                @if ($hidden)<span class="tag tag-hidden">已隱藏</span>@else 顯示中@endif
                @if ($private)・<span class="tag">只有自己看得到</span>@endif
            </dd>
        </dl>
        <p class="prose">{!! nl2br(e($text)) !!}</p>
        @if ($link && ! $hidden)<p><a href="{{ $link }}">到前台看<span class="visually-hidden">（{{ \App\Support\LuEmoji::plain($heading) }}）</span></a></p>@endif

        @if ($bag->any())
            <p class="field-error" role="alert">{{ $bag->first() }}</p>
        @endif
        @if (is_array($done) && ($done[0] ?? null) === $anchor)
            <p class="notice" role="status">{{ $done[1] }}</p>
        @endif
        <div class="content-actions">
            <form method="POST" action="{{ $action($hidden ? 'unhide' : 'hide') }}" class="form form-inline" novalidate>
                @csrf
                <input type="hidden" name="back" value="{{ $back }}">
                <div class="field">
                    <label for="{{ $anchor }}-reason">原因<span class="visually-hidden">（{{ \App\Support\LuEmoji::plain($heading) }}）</span></label>
                    <input id="{{ $anchor }}-reason" type="text" name="reason" list="content-reasons" maxlength="200" required
                           value="{{ $bag->any() && ! $delErr ? old('reason') : '' }}" @if ($bag->has('reason') && ! $delErr) aria-invalid="true" @endif>
                </div>
                <button type="submit" class="button">{{ $hidden ? '恢復顯示' : '隱藏' }}<span class="visually-hidden">（{{ \App\Support\LuEmoji::plain($heading) }}）</span></button>
            </form>
            <details class="content-delete" @if ($delErr) open @endif>
                <summary>刪除…</summary>
                <form method="POST" action="{{ $action('delete') }}" class="form" novalidate>
                    @csrf
                    <input type="hidden" name="form" value="delete">
                    <input type="hidden" name="back" value="{{ $back }}">
                    <div class="field">
                        <label for="{{ $anchor }}-del-reason">刪除原因</label>
                        <input id="{{ $anchor }}-del-reason" type="text" name="reason" list="content-reasons" maxlength="200" required
                               value="{{ $delErr ? old('reason') : '' }}" @if ($delErr && $bag->has('reason')) aria-invalid="true" @endif>
                    </div>
                    <div class="field-check">
                        <input id="{{ $anchor }}-confirm" type="checkbox" name="confirm" value="1" required @if ($delErr && $bag->has('confirm')) aria-invalid="true" @endif>
                        <label for="{{ $anchor }}-confirm">確定要刪除（救不回來；附圖、阿們、留言會一起刪）</label>
                    </div>
                    <button type="submit" class="button button-danger">刪除<span class="visually-hidden">（{{ \App\Support\LuEmoji::plain($heading) }}）</span></button>
                </form>
            </details>
        </div>
    </article>
</li>
