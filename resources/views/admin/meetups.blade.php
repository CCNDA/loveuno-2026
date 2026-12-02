@extends('layouts.app')

@section('title', '約會紀錄')

@section('content')
<h1>約會紀錄</h1>
<p class="meta">只能看，不能改（照舊站 admin/list_date.php）。</p>
@if ($items->isEmpty())
    <p>還沒有約會紀錄。</p>
@else
    {{-- 手機上一筆一張卡片（.table-cards：欄名用 data-label 帶出來），不用左右滑；電腦是一般表格（熊叔叔 12/2「要注意觀看的美觀和舒適」） --}}
    {{-- role 明確寫出來：手機上這張表被 CSS 改成 block／flex，Safari 一帶會丟掉表格語意，報讀靠 role（小布 2026-12-03） --}}
    <table class="news-table table-cards" role="table">
        <caption class="visually-hidden">所有約會，新的在上面</caption>
        <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">邀請的人</th><th scope="col" role="columnheader">被邀請的人</th><th scope="col" role="columnheader">時間地點</th><th scope="col" role="columnheader">狀態</th></tr></thead>
        <tbody role="rowgroup">
            @foreach ($items as $m)
                <tr role="row">
                    <td role="cell" data-label="邀請的人">@if ($m->sender)<a href="{{ route('members.show', $m->sender) }}">{{ $m->sender->name }}</a>@endif</td>
                    <td role="cell" data-label="被邀請的人">@if ($m->recipient)<a href="{{ route('members.show', $m->recipient) }}">{{ $m->recipient->name }}</a>@endif</td>
                    <td role="cell" data-label="時間地點">{{ $m->meet_on->format('Y/n/j') }} {{ $m->meet_time }}・{{ $m->place }}（{{ \App\Models\Meetup::ACTIVITIES[$m->activity] ?? '' }}）</td>
                    <td role="cell" data-label="狀態"><span>{{ $m->stateLabel() }}@if ($m->reply || $m->closing_note)<br><span class="meta">{{ \Illuminate\Support\Str::limit($m->closing_note ?? $m->reply, 60) }}</span>@endif</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    {{ $items->links('partials.pagination') }}
@endif
@endsection
