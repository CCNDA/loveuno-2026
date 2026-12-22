@extends('layouts.app')

@section('title', '現況統計')
@push('head')<script src="{{ asset('js/chart-motion.js') }}?v={{ $appVersion }}" defer></script>@endpush

@section('content')
{{-- 後台統計（熊叔叔 2026-12-20「後台要顯示說明和經營提醒」；Asana 1221684498503589）：全部數字＋每段說明＋照數字自動產生的經營提醒。
     數字跟前台 /stats 同一份（每天清晨排程 stats:snapshot 算好存檔），後台不遮小格子。 --}}
<h1>現況統計</h1>
@if (! $s)
    <p>還沒有統計資料：排程每天 05:20 算一次，也可以在主機跑 <code>php artisan stats:snapshot</code>。</p>
@else
    @php($at = \Illuminate\Support\Carbon::parse($s['computed_at'])->timezone(config('app.timezone')))
    @php($rate = fn ($a, $b) => $b > 0 ? round(100 * $a / $b) . '%' : '—')
    @php($fmt = fn ($v) => $v === null ? '—' : $v)
    @php($B = \App\Support\Chart::class)
    @php($num = fn ($v) => ['v' => $v, 'text' => number_format($v)])
    @php($pc = fn ($v) => ['v' => $v, 'text' => $v === null ? '—' : $v . '%'])
    <p class="meta">資料時間：{{ $at->format('Y/n/j H:i') }}（每天 05:20 更新）。公開頁 <a href="{{ route('stats') }}">愛諾園現況</a> 只放一部分數字、不放說明，少於 10 人的格子不寫確切數字。</p>

    <section aria-labelledby="ad-remind" class="stats-remind">
        <h2 id="ad-remind">經營提醒</h2>
        @php($rem = \App\Services\SiteStats::reminders($s))
        @if ($rem === [])
            <p>目前沒有需要特別注意的地方。</p>
        @else
            <ul class="prose">@foreach ($rem as $r)<li>{{ $r }}</li>@endforeach</ul>
        @endif
    </section>

    <section aria-labelledby="ad-members">
        <h2 id="ad-members">活躍交友會員</h2>
        {{ $B::tiles([['label' => '活躍交友會員', 'text' => number_format($s['members']['total'])], ['label' => '弟兄', 'text' => number_format($s['members']['m'])], ['label' => '姊妹', 'text' => number_format($s['members']['f'])]]) }}
        <figure class="chart">{{ $B::pie('弟兄和姊妹各佔多少', [['name' => '弟兄', 'color' => $B::MEN, 'v' => $s['members']['m'], 'text' => number_format($s['members']['m'])], ['name' => '姊妹', 'color' => $B::WOMEN, 'v' => $s['members']['f'], 'text' => number_format($s['members']['f'])]]) }}</figure>
        <figure class="chart"><figcaption>弟兄、姊妹各有多少比例</figcaption>{{ $B::meters('弟兄和姊妹的大頭照、手機認證、所屬教會比例', [['label' => '大頭照（弟兄）', 'color' => $B::MEN] + $pc($s['members']['m'] ? round(100 * $s['members']['photo']['m'] / $s['members']['m'], 1) : null), ['label' => '大頭照（姊妹）', 'color' => $B::WOMEN] + $pc($s['members']['f'] ? round(100 * $s['members']['photo']['f'] / $s['members']['f'], 1) : null), ['label' => '手機認證有效（弟兄）', 'color' => $B::MEN] + $pc($s['members']['m'] ? round(100 * $s['members']['phone']['m'] / $s['members']['m'], 1) : null), ['label' => '手機認證有效（姊妹）', 'color' => $B::WOMEN] + $pc($s['members']['f'] ? round(100 * $s['members']['phone']['f'] / $s['members']['f'], 1) : null), ['label' => '有填所屬教會（弟兄）', 'color' => $B::MEN] + $pc($s['members']['m'] ? round(100 * $s['members']['church']['m'] / $s['members']['m'], 1) : null), ['label' => '有填所屬教會（姊妹）', 'color' => $B::WOMEN] + $pc($s['members']['f'] ? round(100 * $s['members']['church']['f'] / $s['members']['f'], 1) : null)]) }}</figure>
        <figure class="chart"><figcaption>最近登入的交友會員</figcaption>{{ $B::columns('最近登入的交友會員人數', ['7 天內', '30 天內', '90 天內', '一年內'], array_map(fn ($k) => $num($s['logins'][$k]), ['d7', 'd30', 'd90', 'd365']), $B::ONE) }}</figure>
        <p class="meta">說明：一年內登入過、沒刪除、沒停權的交友會員（舊站搬來的只算交友會員，不含社群會員；新版註冊的都算）。手機認證「有效」是 12 個月內認證過；新版要有效認證才能用送禮、紙條等會員功能。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="ad-members">
        <table class="points-table stats-table">
            <thead><tr><th scope="col"><span class="visually-hidden">項目</span></th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>
                <tr><th scope="row">人數（合計 {{ number_format($s['members']['total']) }}）</th><td>{{ number_format($s['members']['m']) }}</td><td>{{ number_format($s['members']['f']) }}</td></tr>
                <tr><th scope="row">有通過審核的大頭照</th><td>{{ $rate($s['members']['photo']['m'], $s['members']['m']) }}</td><td>{{ $rate($s['members']['photo']['f'], $s['members']['f']) }}</td></tr>
                <tr><th scope="row">手機認證有效</th><td>{{ $rate($s['members']['phone']['m'], $s['members']['m']) }}</td><td>{{ $rate($s['members']['phone']['f'], $s['members']['f']) }}</td></tr>
                <tr><th scope="row">有填所屬教會</th><td>{{ $rate($s['members']['church']['m'], $s['members']['m']) }}</td><td>{{ $rate($s['members']['church']['f'], $s['members']['f']) }}</td></tr>
                <tr><th scope="row">平均年齡</th><td>{{ $fmt($s['avg_age']['m']) }}</td><td>{{ $fmt($s['avg_age']['f']) }}</td></tr>
            </tbody>
        </table>
        </div>
        <p class="meta">最近登入（交友會員，不限一年）：7 天內 {{ number_format($s['logins']['d7']) }}、30 天內 {{ number_format($s['logins']['d30']) }}、90 天內 {{ number_format($s['logins']['d90']) }}、一年內 {{ number_format($s['logins']['d365']) }} 人。</p>
    </section>

    <section aria-labelledby="ad-age">
        <h2 id="ad-age">年齡、地區、婚姻</h2>
        <figure class="chart">{{ $B::pyramid('活躍交友會員的年齡分布，左邊弟兄、右邊姊妹', array_column($s['age'], 'band'), ['name' => '弟兄', 'color' => $B::MEN, 'values' => array_map(fn ($a) => $num($a['m']), $s['age'])], ['name' => '姊妹', 'color' => $B::WOMEN, 'values' => array_map(fn ($a) => $num($a['f']), $s['age'])]) }}</figure>
        <figure class="chart">{{ $B::bars('活躍交友會員住在哪裡', array_column($s['region'], 'name'), [['name' => '人數', 'color' => $B::ONE, 'values' => array_map(fn ($r) => $num($r['n']), $s['region'])]]) }}</figure>
        @php($mColor = ['未婚' => $B::VIOLET, '離婚' => $B::ORANGE, '喪偶' => $B::AQUA])
        <figure class="chart">{{ $B::pie('婚姻狀態各佔多少', array_map(fn ($r) => ['name' => $r['name'], 'color' => $mColor[$r['name']] ?? ($r['name'] === '其他或沒填' ? $B::GRAY : $B::GRAY_LIGHT), 'v' => $r['n'], 'text' => number_format($r['n'])], $s['marital'])) }}</figure>
        <p class="meta">說明：年齡用出生年推算；地區照會員填的居住地分區，港澳、中國大陸、其他海外是海外華人。離婚、喪偶後再尋找的會員也不少，公告、活動用語要讓他們覺得被接納。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="年齡">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">年齡</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>@foreach ($s['age'] as $a)<tr><th scope="row">{{ $a['band'] }}</th><td>{{ number_format($a['m']) }}</td><td>{{ number_format($a['f']) }}</td></tr>@endforeach</tbody>
        </table>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="地區">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">地區</th><th scope="col">人數</th></tr></thead>
            <tbody>@foreach ($s['region'] as $r)<tr><th scope="row">{{ $r['name'] }}</th><td>{{ number_format($r['n']) }}</td></tr>@endforeach</tbody>
        </table>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="婚姻狀態">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">婚姻狀態</th><th scope="col">人數</th></tr></thead>
            <tbody>@foreach ($s['marital'] as $r)<tr><th scope="row">{{ $r['name'] }}</th><td>{{ number_format($r['n']) }}</td></tr>@endforeach</tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="ad-yearly">
        <h2 id="ad-yearly">每年的互動與註冊</h2>
        <figure class="chart chart-wide">{{ $B::line('每年的禮物份數和紙條張數', array_column($s['yearly'], 'year'), [['name' => '禮物（份）', 'color' => $B::VIOLET, 'values' => array_map(fn ($y) => $num($y['gifts']), $s['yearly'])], ['name' => '紙條（張）', 'color' => $B::ORANGE, 'values' => array_map(fn ($y) => $num($y['notes']), $s['yearly'])]]) }}</figure>
        <figure class="chart"><figcaption>各年註冊的帳號數</figcaption>{{ $B::columns('各年註冊的帳號數', array_map(fn ($y) => (string) $y['year'], array_slice($s['signups'], -8)), array_map(fn ($y) => $num($y['n']), array_slice($s['signups'], -8)), $B::ONE) }}</figure>
        <p class="meta">說明：今年那一列只算到資料時間，跟去年比要照天數換算。「送過禮物的人」是那一年送過至少一份禮物的會員數，比禮物份數更能看出有多少人在用。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="每年的互動">
        <table class="points-table stats-table">
            <thead><tr><th scope="col">年</th><th scope="col">禮物</th><th scope="col">紙條</th><th scope="col">送過禮物的人</th></tr></thead>
            <tbody>@foreach ($s['yearly'] as $y)<tr><th scope="row">{{ $y['year'] }}</th><td>{{ number_format($y['gifts']) }}</td><td>{{ number_format($y['notes']) }}</td><td>{{ number_format($y['senders']) }}</td></tr>@endforeach</tbody>
        </table>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="每年註冊">
        <table class="points-table stats-table">
            <caption>各年註冊的帳號，現在一年內還有登入的比例</caption>
            <thead><tr><th scope="col">註冊年</th><th scope="col">帳號數</th><th scope="col">還在用</th></tr></thead>
            <tbody>@foreach ($s['signups'] as $y)<tr><th scope="row">{{ $y['year'] }}</th><td>{{ number_format($y['n']) }}</td><td>{{ $y['pct'] }}%</td></tr>@endforeach</tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="ad-mf">
        <h2 id="ad-mf">交友裡的男女差異（近 24 個月，異性之間）</h2>
        <figure class="chart">{{ $B::meters('回應比例', [['label' => '送禮後收到回禮（弟兄送的）', 'color' => $B::MEN] + $pc($s['gift_back']['m']['pct']), ['label' => '送禮後收到回禮（姊妹送的）', 'color' => $B::WOMEN] + $pc($s['gift_back']['f']['pct']), ['label' => '紙條話題有回覆（弟兄開的）', 'color' => $B::MEN] + $pc($s['note_reply']['m']['pct']), ['label' => '紙條話題有回覆（姊妹開的）', 'color' => $B::WOMEN] + $pc($s['note_reply']['f']['pct']), ['label' => '前 10% 收禮者拿走的禮物（弟兄）', 'color' => $B::MEN] + $pc($s['top10']['m']['pct']), ['label' => '前 10% 收禮者拿走的禮物（姊妹）', 'color' => $B::WOMEN] + $pc($s['top10']['f']['pct'])]) }}</figure>
        <figure class="chart"><figcaption>一年內收過禮物的比例（被看見的機會）</figcaption>{{ $B::bars('一年內收過禮物的比例，依年齡，弟兄和姊妹', \App\Services\SiteStats::AGE_BANDS, [['name' => '弟兄', 'color' => $B::MEN, 'values' => array_map(fn ($b) => $pc($s['got_gift']['m'][$b]['pct'] ?? null), \App\Services\SiteStats::AGE_BANDS)], ['name' => '姊妹', 'color' => $B::WOMEN, 'values' => array_map(fn ($b) => $pc($s['got_gift']['f'][$b]['pct'] ?? null), \App\Services\SiteStats::AGE_BANDS)]], 100) }}</figure>
        <p class="meta">說明：這一段容易被解讀成壓力，只放後台、不公開。回禮是對方 30 天內回送禮物；紙條回覆是開了話題後對方有回。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="ad-mf">
        <table class="points-table stats-table">
            <thead><tr><th scope="col"><span class="visually-hidden">項目</span></th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>
                <tr><th scope="row">送出的禮物（份）</th><td>{{ number_format($s['gift_direction']['mf']) }}</td><td>{{ number_format($s['gift_direction']['fm']) }}</td></tr>
                <tr><th scope="row">送禮後收到回禮</th><td>{{ $fmt($s['gift_back']['m']['pct']) }}%</td><td>{{ $fmt($s['gift_back']['f']['pct']) }}%</td></tr>
                <tr><th scope="row">開的紙條話題有回覆</th><td>{{ $fmt($s['note_reply']['m']['pct']) }}%</td><td>{{ $fmt($s['note_reply']['f']['pct']) }}%</td></tr>
                <tr><th scope="row">送禮對象平均比自己年輕（歲）</th><td>{{ $fmt($s['age_gap']['m']['younger']) }}</td><td>{{ $fmt($s['age_gap']['f']['younger']) }}</td></tr>
                <tr><th scope="row">擇偶年齡設定（相對自己，歲）</th><td>{{ $fmt($s['pref']['m']['lo']) }} ～ {{ $fmt($s['pref']['m']['hi']) }}</td><td>{{ $fmt($s['pref']['f']['lo']) }} ～ {{ $fmt($s['pref']['f']['hi']) }}</td></tr>
                <tr><th scope="row">收禮最多的前 10% 拿走的禮物（近 12 個月）</th><td>{{ $fmt($s['top10']['m']['pct']) }}%</td><td>{{ $fmt($s['top10']['f']['pct']) }}%</td></tr>
            </tbody>
        </table>
        </div>
        <p class="meta">「送禮對象平均比自己年輕」是負數就是送給比自己年長的。擇偶設定例如「-15 ～ -1」是想找小自己 15 歲到 1 歲的。禮物送到不同地區的比例：{{ $fmt($s['cross_region']['pct']) }}%（距離不是問題）。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="一年內收過禮物的比例">
        <table class="points-table stats-table">
            <caption>一年內收過禮物的活躍交友會員（被看見的機會）</caption>
            <thead><tr><th scope="col">年齡</th><th scope="col">弟兄</th><th scope="col">姊妹</th></tr></thead>
            <tbody>
                @foreach (\App\Services\SiteStats::AGE_BANDS as $b)
                    <tr><th scope="row">{{ $b }}</th>@foreach (['m', 'f'] as $g)<td>@if (isset($s['got_gift'][$g][$b])){{ $s['got_gift'][$g][$b]['pct'] }}%（{{ number_format($s['got_gift'][$g][$b]['n']) }} 人）@else — @endif</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </section>

    <section aria-labelledby="ad-love">
        <h2 id="ad-love">愛的見證</h2>
        {{ $B::tiles([['label' => '篇愛的見證已刊出', 'text' => number_format($s['love_stories'])]]) }}
        <p>已刊出 {{ number_format($s['love_stories']) }} 篇。見證是最有說服力的公開資訊，可以邀請成對的會員投稿。</p>
    </section>
@endif
@endsection
