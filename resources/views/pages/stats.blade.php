@extends('layouts.app')

@section('title', '愛諾園現況')
@section('main_class', 'wrap wrap-wide center-main page-card stats-page')
@push('head')<script src="{{ asset('js/chart-motion.js') }}?v={{ $appVersion }}" defer></script>@endpush

@section('content')
{{-- 公開統計（熊叔叔 2026-12-20「前台只顯示數據」；Asana 1221684498503589）：只放數字，不放解讀。
     每格少於 10 人寫「少於 10」、比例的分母少於 10 不顯示；數字每天清晨更新一次（排程 stats:snapshot）。 --}}
@php($S = \App\Services\SiteStats::class)
@php($B = \App\Support\Chart::class)
<h1>愛諾園現況</h1>
@if (! $s)
    <p>統計資料準備中，請明天再來看看。</p>
@else
    <p class="meta">資料更新：{{ \Illuminate\Support\Carbon::parse($s['computed_at'])->timezone(config('app.timezone'))->format('Y/n/j') }}。「活躍交友會員」是一年內登入過的交友會員；少於 10 人的格子不寫確切數字。</p>

    <section aria-labelledby="st-members">
        <h2 id="st-members">活躍交友會員</h2>
        @php($mf = $S::cells(['m' => $s['members']['m'], 'f' => $s['members']['f']]))
        {{ $B::tiles([['label' => '活躍交友會員', 'text' => $S::cell($s['members']['total'])], ['label' => '弟兄', 'text' => $mf['m']], ['label' => '姊妹', 'text' => $mf['f']]]) }}
        @unless (str_starts_with($mf['m'], '少於'))
        <figure class="chart">{{ $B::pie('弟兄和姊妹各佔多少', [['name' => '弟兄', 'color' => $B::MEN, 'v' => $s['members']['m'], 'text' => $mf['m']], ['name' => '姊妹', 'color' => $B::WOMEN, 'v' => $s['members']['f'], 'text' => $mf['f']]]) }}</figure>
        @endunless
        <figure class="chart"><figcaption>最近登入的交友會員</figcaption>{{ $B::columns('最近登入的交友會員人數', ['7 天內', '30 天內', '90 天內', '一年內'], array_map(fn ($k) => $B::cell($s['logins'][$k], $S::cell($s['logins'][$k])), ['d7', 'd30', 'd90', 'd365']), $B::ONE) }}</figure>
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
        {{-- 每個性別那一欄也走 cells()：哪天出生年變必填，各欄加總就等於公開人數，只遮一格就算得回來（小布 12/20 第 1 點） --}}
        @php($ageText = ['m' => $S::cells(array_column($s['age'], 'm')), 'f' => $S::cells(array_column($s['age'], 'f'))])
        @php($ageCells = fn ($g) => array_map(fn ($a, $t) => $B::cell($a[$g], $t), $s['age'], $ageText[$g]))
        <figure class="chart">{{ $B::pyramid('活躍交友會員的年齡分布，左邊弟兄、右邊姊妹', array_column($s['age'], 'band'), ['name' => '弟兄', 'color' => $B::MEN, 'values' => $ageCells('m')], ['name' => '姊妹', 'color' => $B::WOMEN, 'values' => $ageCells('f')]) }}</figure>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-age">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">年齡</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>
                @foreach ($s['age'] as $i => $a)
                    <tr><th scope="row">{{ $a['band'] }}</th><td>{{ $ageText['m'][$i] }}</td><td>{{ $ageText['f'][$i] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-region">
        <h2 id="st-region">住在哪裡</h2>
        @php($rc = $S::cells(array_column($s['region'], 'n')))
        <figure class="chart">{{ $B::bars('活躍交友會員住在哪裡', array_column($s['region'], 'name'), [['name' => '人數', 'color' => $B::ONE, 'values' => array_map(fn ($r, $t) => $B::cell($r['n'], $t), $s['region'], $rc)]]) }}</figure>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-region">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">地區</th><th scope="col">人數</th></tr></thead>
            <tbody>
                @foreach ($s['region'] as $i => $r)
                    <tr><th scope="row">{{ $r['name'] }}</th><td>{{ $rc[$i] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-marital">
        <h2 id="st-marital">婚姻狀態</h2>
        @php($mc = $S::cells(array_column($s['marital'], 'n')))
        @php($mColor = ['未婚' => $B::VIOLET, '離婚' => $B::ORANGE, '喪偶' => $B::AQUA])
        @php($mParts = []) @php($mHidden = 0)
        @foreach ($s['marital'] as $k => $r)
            @if (str_starts_with($mc[$k], '少於')) @php($mHidden += $r['n']) @else @php($mParts[] = ['name' => $r['name'], 'color' => $mColor[$r['name']] ?? ($r['name'] === '沒填' ? $B::GRAY : $B::GRAY_LIGHT), 'v' => $r['n'], 'text' => $mc[$k]]) @endif
        @endforeach
        @if ($mHidden > 0) @php($mParts[] = ['name' => '人數少的幾項合併', 'color' => $B::GRAY_LIGHT, 'v' => $mHidden, 'text' => '']) @endif
        <figure class="chart">{{ $B::pie('婚姻狀態各佔多少', $mParts) }}</figure>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-marital">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">婚姻狀態</th><th scope="col">人數</th></tr></thead>
            <tbody>
                @foreach ($s['marital'] as $i => $r)
                    <tr><th scope="row">{{ $r['name'] }}</th><td>{{ $mc[$i] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-yearly">
        <h2 id="st-yearly">每年的互動</h2>
        @php($yrs = array_map(fn ($y) => (string) $y['year'] . ($y === end($s['yearly']) ? ' 到目前' : ''), $s['yearly']))
        <figure class="chart chart-wide">{{ $B::line('每年的禮物份數和紙條張數', $yrs, [['name' => '禮物（份）', 'color' => $B::VIOLET, 'values' => array_map(fn ($y) => $B::cell($y['gifts'], $S::cell($y['gifts'])), $s['yearly'])], ['name' => '紙條（張）', 'color' => $B::ORANGE, 'values' => array_map(fn ($y) => $B::cell($y['notes'], $S::cell($y['notes'])), $s['yearly'])]]) }}</figure>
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
        @php($rr = fn ($k, $g) => $B::cell($s[$k][$g]['pct'], $S::pct($s[$k][$g]['pct'], (int) ($s[$k][$g]['people'] ?? 0))))
        <figure class="chart">{{ $B::meters('有收到回應的比例', [['label' => '紙條話題有回覆（弟兄先開始）', 'color' => $B::MEN] + $rr('note_reply', 'm'), ['label' => '紙條話題有回覆（姊妹先開始）', 'color' => $B::WOMEN] + $rr('note_reply', 'f'), ['label' => '送禮後收到回禮（弟兄送的）', 'color' => $B::MEN] + $rr('gift_back', 'm'), ['label' => '送禮後收到回禮（姊妹送的）', 'color' => $B::WOMEN] + $rr('gift_back', 'f')]) }}</figure>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-reply">
        <table class="points-table stats-table">
            <thead><tr><th scope="col"><span class="visually-hidden">項目</span></th><th scope="col">弟兄先開始</th><th scope="col">姊妹先開始</th></tr></thead>
            <tbody>
                <tr><th scope="row">紙條話題有收到回覆</th><td>{{ $S::pct($s['note_reply']['m']['pct'], (int) ($s['note_reply']['m']['people'] ?? 0)) }}</td><td>{{ $S::pct($s['note_reply']['f']['pct'], (int) ($s['note_reply']['f']['people'] ?? 0)) }}</td></tr>
                <tr><th scope="row">送禮物後 30 天內收到回禮</th><td>{{ $S::pct($s['gift_back']['m']['pct'], (int) ($s['gift_back']['m']['people'] ?? 0)) }}</td><td>{{ $S::pct($s['gift_back']['f']['pct'], (int) ($s['gift_back']['f']['people'] ?? 0)) }}</td></tr>
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="st-love">
        <h2 id="st-love">愛的見證</h2>
        {{ $B::tiles([['label' => '篇愛的見證已刊出', 'text' => $S::cell($s['love_stories'])]]) }}
        <p>已刊出 {{ $S::cell($s['love_stories']) }} 篇，<a href="{{ route('love-stories.index') }}">到愛的見證看看</a>。</p>
    </section>
@endif
@endsection
