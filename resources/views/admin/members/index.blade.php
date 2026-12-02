@extends('layouts.app')

@section('title', '會員管理')

@section('content')
<h1>會員管理</h1>
<form method="GET" action="{{ route('admin.members') }}" class="form form-wide" role="search">
    <div class="field">
        <label for="q">找會員</label>
        <p id="q-hint" class="hint">會員編號（新站或舊站的）、Email、暱稱、手機都可以，打一部分也行。</p>
        <input id="q" name="q" type="search" maxlength="100" value="{{ $q }}" aria-describedby="q-hint">
    </div>
    <fieldset class="field">
        <legend>只看</legend>
        @foreach (['' => '全部', 'suspended' => "停權中（{$suspendedCount}）", 'unverified' => 'Email 或手機還沒驗證', 'deleted' => '已註銷'] as $v => $label)
            <div class="field-check">
                <input id="filter-{{ $v ?: 'all' }}" name="filter" type="radio" value="{{ $v }}" @checked($filter === $v)>
                <label for="filter-{{ $v ?: 'all' }}">{{ $label }}</label>
            </div>
        @endforeach
    </fieldset>
    <button type="submit" class="button">搜尋</button>
</form>

@if ($users->isEmpty())
    <p>找不到符合的會員。</p>
@else
    <p class="meta">共 {{ $users->total() }} 位，新註冊的在上面。</p>
    {{-- 手機上一筆一張卡片（.table-cards：欄名用 data-label 帶出來），不用左右滑；電腦是一般表格（熊叔叔 12/2「要注意觀看的美觀和舒適」） --}}
    {{-- role 明確寫出來：手機上這張表被 CSS 改成 block／flex，Safari 一帶會丟掉表格語意，報讀靠 role（小布 2026-12-03） --}}
    <table class="news-table table-cards" role="table">
        <caption class="visually-hidden">會員列表</caption>
        <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">編號</th><th scope="col" role="columnheader">暱稱</th><th scope="col" role="columnheader">Email</th><th scope="col" role="columnheader">狀態</th><th scope="col" role="columnheader">註冊</th><th scope="col" role="columnheader">最後登入</th></tr></thead>
        <tbody role="rowgroup">
            @foreach ($users as $u)
                <tr role="row">
                    <td role="cell" data-label="編號"><span>#{{ $u->id }}@if ($u->legacy_id)<br><span class="meta">舊站 {{ $u->legacy_id }}</span>@endif</span></td>
                    <td role="cell" class="card-title"><a href="{{ route('admin.members.show', $u) }}">{{ $u->name }}</a></td>
                    <td role="cell" data-label="Email">{{ $u->email }}</td>
                    <td role="cell" data-label="狀態"><span>@include('admin.members.status', ['m' => $u])</span></td>
                    <td role="cell" data-label="註冊">{{ $u->created_at?->shown()->format('Y/n/j') }}</td>
                    <td role="cell" data-label="最後登入">{{ $u->last_login_at?->shown()->format('Y/n/j') ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    {{ $users->links('partials.pagination') }}
@endif
@endsection
