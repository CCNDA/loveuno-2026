{{-- 內容管理的一筆（日記／代禱／留言共用）。$action(op) 給表單網址；錯誤放在這一筆自己的 error bag --}}
@php($bag = $errors->getBag($anchor))
<li class="report-item">
    <article aria-labelledby="{{ $anchor }}">
        <h3 id="{{ $anchor }}" tabindex="-1">{{ $heading }}</h3>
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
        @if ($link && ! $hidden)<p><a href="{{ $link }}">到前台看<span class="visually-hidden">（{{ $heading }}）</span></a></p>@endif

        @if ($bag->any())
            <p class="field-error" role="alert">{{ $bag->first() }}</p>
        @endif
        <div class="content-actions">
            <form method="POST" action="{{ $action($hidden ? 'unhide' : 'hide') }}" class="form form-inline" novalidate>
                @csrf
                <input type="hidden" name="back" value="{{ $back }}">
                <label for="{{ $anchor }}-reason">原因<span class="visually-hidden">（{{ $heading }}）</span></label>
                <input id="{{ $anchor }}-reason" name="reason" list="content-reasons" maxlength="200" required
                       value="{{ $bag->any() ? old('reason') : '' }}" @if ($bag->has('reason')) aria-invalid="true" @endif>
                <button type="submit" class="button">{{ $hidden ? '恢復顯示' : '隱藏' }}<span class="visually-hidden">（{{ $heading }}）</span></button>
            </form>
            <details class="content-delete">
                <summary>刪除…</summary>
                <form method="POST" action="{{ $action('delete') }}" class="form" novalidate>
                    @csrf
                    <input type="hidden" name="back" value="{{ $back }}">
                    <div class="field">
                        <label for="{{ $anchor }}-del-reason">刪除原因</label>
                        <input id="{{ $anchor }}-del-reason" name="reason" list="content-reasons" maxlength="200" required>
                    </div>
                    <div class="field-check">
                        <input id="{{ $anchor }}-confirm" type="checkbox" name="confirm" value="1" required>
                        <label for="{{ $anchor }}-confirm">確定要刪除（救不回來；附圖、阿們、留言會一起刪）</label>
                    </div>
                    <button type="submit" class="button button-danger">刪除<span class="visually-hidden">（{{ $heading }}）</span></button>
                </form>
            </details>
        </div>
    </article>
</li>
