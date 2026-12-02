@extends('layouts.app')

@section('title', '約會紀錄')

@section('content')
<h1>約會紀錄</h1>
<p class="meta">只能看，不能改（照舊站 admin/list_date.php）。</p>
@if ($items->isEmpty())
    <p>還沒有約會紀錄。</p>
@else
    {{-- 手機上一筆一張卡片（.table-cards：欄名用 data-label 帶出來），不用左右滑；電腦是一般表格（熊叔叔 12/2「要注意觀看的美觀和舒適」） --}}
    <table class="news-table table-cards">
        <caption class="visually-hidden">所有約會，新的在上面</caption>
        <thead><tr><th scope="col">邀請的人</th><th scope="col">被邀請的人</th><th scope="col">時間地點</th><th scope="col">狀態</th></tr></thead>
        <tbody>
            @foreach ($items as $m)
                <tr>
                    <td data-label="邀請的人">@if ($m->sender)<a href="{{ route('members.show', $m->sender) }}">{{ $m->sender->name }}</a>@endif</td>
                    <td data-label="被邀請的人">@if ($m->recipient)<a href="{{ route('members.show', $m->recipient) }}">{{ $m->recipient->name }}</a>@endif</td>
                    <td data-label="時間地點">{{ $m->meet_on->format('Y/n/j') }} {{ $m->meet_time }}・{{ $m->place }}（{{ \App\Models\Meetup::ACTIVITIES[$m->activity] ?? '' }}）</td>
                    <td data-label="狀態"><span>{{ $m->stateLabel() }}@if ($m->reply || $m->closing_note)<br><span class="meta">{{ \Illuminate\Support\Str::limit($m->closing_note ?? $m->reply, 60) }}</span>@endif</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    {{ $items->links('partials.pagination') }}
@endif
@endsection
