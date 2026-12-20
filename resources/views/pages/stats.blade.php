@extends('layouts.app')

@section('title', '愛諾園現況')
@section('main_class', 'wrap wrap-wide center-main page-card stats-page')

@section('content')
{{-- 公開統計（熊叔叔 2026-12-20「前台只顯示數據」；Asana 1221684498503589）：只放數字，不放解讀。
     每格少於 10 人寫「少於 10」、比例的分母少於 10 不顯示；數字每天清晨更新一次（排程 stats:snapshot）。 --}}
@php($S = \App\Services\SiteStats::class)
<h1>愛諾園現況</h1>
@if (! $s)
    <p>統計資料準備中，請明天再來看看。</p>
@else
    <p class="meta">資料更新：{{ \Illuminate\Support\Carbon::parse($s['computed_at'])->timezone(config('app.timezone'))->format('Y/n/j') }}。「活躍交友會員」是一年內登入過的交友會員；少於 10 人的格子不寫確切數字。</p>

    <section aria-labelledby="st-members">
        <h2 id="st-members">活躍交友會員</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-members">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">合計</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            @php($mf = $S::cells(['m' => $s['members']['m'], 'f' => $s['members']['f']]))
            <tbody><tr><td>{{ $S::cell($s['members']['total']) }}</td><td>{{ $mf['m'] }}</td><td>{{ $mf['f'] }}</td></tr></tbody>
        </table>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="最近登入">
        <table class="points-table stats-table">
            <caption>最近登入的交友會員</caption>
            <thead><tr><th scope="col">7 天內</th><th scope="col">30 天內</th><th scope="col">90 天內</th><th scope="col">一年內</th></tr></thead>
            <tbody><tr>@foreach (['d7', 'd30', 'd90', 'd365'] as $k)<td>{{ $S::cell($s['logins'][$k]) }}</td>@endforeach</tr></tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-age">
        <h2 id="st-age">年齡</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-age">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">年齡</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>
                @foreach ($s['age'] as $a)
                    <tr><th scope="row">{{ $a['band'] }}</th><td>{{ $S::cell($a['m']) }}</td><td>{{ $S::cell($a['f']) }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-region">
        <h2 id="st-region">住在哪裡</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-region">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">地區</th><th scope="col">人數</th></tr></thead>
            <tbody>
                @php($rc = $S::cells(array_column($s['region'], 'n')))
                @foreach ($s['region'] as $i => $r)
                    <tr><th scope="row">{{ $r['name'] }}</th><td>{{ $rc[$i] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-marital">
        <h2 id="st-marital">婚姻狀態</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-marital">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">婚姻狀態</th><th scope="col">人數</th></tr></thead>
            <tbody>
                @php($mc = $S::cells(array_column($s['marital'], 'n')))
                @foreach ($s['marital'] as $i => $r)
                    <tr><th scope="row">{{ $r['name'] }}</th><td>{{ $mc[$i] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-yearly">
        <h2 id="st-yearly">每年的互動</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-yearly">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">年</th><th scope="col">禮物</th><th scope="col">紙條</th><th scope="col">送過禮物的人</th></tr></thead>
            <tbody>
                @foreach ($s['yearly'] as $y)
                    <tr><th scope="row">{{ $y['year'] }}@if ($loop->last)（到 {{ \Illuminate\Support\Carbon::parse($s['computed_at'])->timezone(config('app.timezone'))->format('n/j') }}）@endif</th><td>{{ $S::cell($y['gifts']) }}</td><td>{{ $S::cell($y['notes']) }}</td><td>{{ $S::cell($y['senders']) }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-reply">
        <h2 id="st-reply">回應（近 24 個月）</h2>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-reply">
        <table class="points-table stats-table">
            <thead><tr><th scope="col"><span class="visually-hidden">項目</span></th><th scope="col">弟兄先開始</th><th scope="col">姊妹先開始</th></tr></thead>
            <tbody>
                <tr><th scope="row">紙條話題有收到回覆</th><td>{{ $S::pct($s['note_reply']['m']['pct'], (int) $s['note_reply']['m']['n']) }}</td><td>{{ $S::pct($s['note_reply']['f']['pct'], (int) $s['note_reply']['f']['n']) }}</td></tr>
                <tr><th scope="row">送禮物後 30 天內收到回禮</th><td>{{ $S::pct($s['gift_back']['m']['pct'], (int) $s['gift_back']['m']['n']) }}</td><td>{{ $S::pct($s['gift_back']['f']['pct'], (int) $s['gift_back']['f']['n']) }}</td></tr>
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-love">
        <h2 id="st-love">愛的見證</h2>
        <p>已刊出 {{ $S::cell($s['love_stories']) }} 篇，<a href="{{ route('love-stories.index') }}">到愛的見證看看</a>。</p>
    </section>
@endif
@endsection
