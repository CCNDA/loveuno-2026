@extends('layouts.app')

@section('title', '愛諾園現況')
@section('main_class', 'wrap wrap-wide center-main page-card stats-page')
@push('head')<script src="{{ asset('js/chart-motion.js') }}?v={{ $appVersion }}" defer></script>@endpush

@section('content')
{{-- 公開統計（熊叔叔 2026-12-20「前台只顯示數據」；Asana 1221684498503589）：只放數字，不放解讀。
     每格少於 10 人寫「少於 10」、為了保護別格而遮的寫「不公開」、比例的分母少於 10 不顯示；人數取到 5 的倍數；
     圖的長度、角度只用顯示出來的數字（Chart::cell）。
     讀的是每月一份的公開檔（SiteStats::latestPublic），只有人口組成和每年總數；回應比例、最近登入這種個人行為的數字只在後台（小鹿 12/20 第二輪）。 --}}
@php($S = \App\Services\SiteStats::class)
@php($B = \App\Support\Chart::class)
<h1>愛諾園現況</h1>
@if (! $s)
    <p>統計資料準備中，請明天再來看看。</p>
@else
    <p class="meta">每月更新一次，這次是 {{ \Illuminate\Support\Carbon::parse($s['computed_at'])->timezone(config('app.timezone'))->format('Y/n/j') }}。「活躍交友會員」是一年內登入過的交友會員；人數四捨五入到 5 的倍數；少於 10 人的格子不寫數字，為了不讓別格被算出來而遮的寫「不公開」。</p>

    <section aria-labelledby="st-members">
        <h2 id="st-members">活躍交友會員</h2>
        @php($mf = $S::cells(['m' => $s['members']['m'], 'f' => $s['members']['f']]))
        {{ $B::tiles([['label' => '活躍交友會員', 'text' => $S::cell($s['members']['total'])], ['label' => '弟兄', 'text' => $mf['m']], ['label' => '姊妹', 'text' => $mf['f']]]) }}
        @unless ($S::hidden($mf['m']) || $S::hidden($mf['f']))
        <figure class="chart">{{ $B::pie('弟兄和姊妹各佔多少', [['name' => '弟兄', 'color' => $B::MEN] + $B::cell(null, $mf['m']), ['name' => '姊妹', 'color' => $B::WOMEN] + $B::cell(null, $mf['f'])]) }}</figure>
        @endunless
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="st-members">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">合計</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            @php($mf = $S::cells(['m' => $s['members']['m'], 'f' => $s['members']['f']]))
            <tbody><tr><td>{{ $S::cell($s['members']['total']) }}</td><td>{{ $mf['m'] }}</td><td>{{ $mf['f'] }}</td></tr></tbody>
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
        {{-- 有任何一格被遮就不畫圓餅：把被遮的合併成一份，那一份的大小（總數減掉其他）就把少數類別算回來了（小鹿 12/20） --}}
        @if (collect($mc)->contains(fn ($t) => $S::hidden($t)))
            <p class="meta">有人數少的類別，不畫圓餅圖，數字見下表。</p>
        @else
            <figure class="chart">{{ $B::pie('婚姻狀態各佔多少', array_map(fn ($r, $t) => ['name' => $r['name'], 'color' => $mColor[$r['name']] ?? ($r['name'] === '沒填' ? $B::GRAY : $B::GRAY_LIGHT)] + $B::cell(null, $t), $s['marital'], $mc)) }}</figure>
        @endif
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

    <section aria-labelledby="st-love">
        <h2 id="st-love">愛的見證</h2>
        {{ $B::tiles([['label' => '篇愛的見證已刊出', 'text' => $S::cell($s['love_stories'])]]) }}
        <p>已刊出 {{ $S::cell($s['love_stories']) }} 篇，<a href="{{ route('love-stories.index') }}">到愛的見證看看</a>。</p>
    </section>
@endif
@endsection
