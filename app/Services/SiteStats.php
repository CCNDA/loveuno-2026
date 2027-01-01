<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

// 愛諾園現況統計（熊叔叔 2026-12-20 TG「統計公開資料，針對交友網站現況公示分析」「前台只顯示數據，後台要顯示說明和經營提醒」；
// Asana 1221684498503589）。
// 整套查詢在正式庫約 15 秒，所以不在開頁時算：每天排程 stats:snapshot 算一次存成 JSON，前台、後台都只讀那份。
// 只存彙總數字，不存任何會員 ID、名字。前台每格少於 10 人顯示「少於 10」（cell()），比例的分母少於 10 不顯示（pct()）。
// 前台的人數、份數都四捨五入到 5 的倍數（shown()）：不同表格、不同天的數字相減，算不出「多了 1 個人」（小鹿 12/20 跨模型審查）。
class SiteStats
{
    public const FILE = 'site-stats.json';

    /**
     * 前台那份：每月最後一天 23:50 的排程（stats:snapshot --public）從當天的整份挑出公開欄位另存，到下個月底都不變
     * （熊叔叔 2027-01-01「每月最後一天更新一次」；原本是每月第一次排程換）。只有這一次會換，每天 05:20 那次只更新後台（那次沒跑到才由 05:20 用月底的數字補發，見 publishMissed）（小鹿 12/20 第二輪：每天更新的話，
     * 知道「這兩天只有一個人變動」的人能從數字跳動推回那個人；改成一個月一份，並且只放人口組成這類不隨單一互動跳動的數字）。
     * 回應比例、最近登入這種「個人行為」的數字不公開，只在後台。
     */
    public const PUBLIC_FILE = 'site-stats-public.json';

    /**
     * 月底當天（05:20 或 23:50）算的公開數字，一個月一個檔：site-stats-month-end-2027-01.json。上個月的和這個月的候補分開，
     * 這個月底早上先存候補時，上個月那份還在，前台檔壞了照樣救得回來（小鹿 1/1 第二輪第 2 點）。
     * 23:50 那次沒跑到時，隔天起第一次排程用它補發。沒有這份就不補，絕不拿月中的數字頂上。
     */
    public const MONTH_END_PREFIX = 'site-stats-month-end-';

    /** 月底的檔留幾個月（上個月一定要在；多留一個月方便對照） */
    private const MONTH_END_KEEP = 3;

    public const PUBLIC_KEYS = ['computed_at', 'members', 'age', 'region', 'marital', 'yearly', 'love_stories'];

    /** 每年總數列今年和前幾年 */
    private const YEARS_BACK = 4;

    /** 換檔時的鎖：每天那支和月底那支共用，手動跑也一樣要等 */
    public const LOCK_FILE = 'site-stats.lock';

    public const MIN_CELL = 10;

    /** 前台數字取到幾的倍數 */
    public const ROUND_TO = 5;

    /** 次要遮蔽的格子（本身不少於 10，是為了保護別格才遮）寫這個，不寫「少於 10」以免寫錯（小鹿 12/20） */
    public const SECONDARY = '不公開';


    /** 回應比例只算「已經有時間回」的：禮物送出滿 30 天、紙條話題開了滿 14 天（小布 12/20 審查 A） */
    public const GIFT_BACK_DAYS = 30;

    public const NOTE_WAIT_DAYS = 14;

    /** 經營提醒的門檻（小布 12/20 建議集中一處；熊叔叔要調整只改這裡） */
    public const REMIND = [
        'phone_pct' => 60,       // 手機認證還有效的比例低於這個 %
        'young_share' => 0.1,    // 29 歲以下佔比低於這個
        'gift_back_ratio' => 1.5, // 女生回禮率是男生的幾倍以上
        'top10_pct' => 40,       // 前 10% 女生拿走的禮物 % 以上
        'young_got_pct' => 40,   // 29 歲以下男生一年內收過禮物的 % 低於這個
        'yearly_drop' => 0.8,    // 今年照天數換算不到去年的幾成
    ];

    // 「活躍交友會員」：沒刪除、沒停權、一年內有登入；舊站搬來的只算交友會員（舊站 status 2），新版註冊的沒有舊站狀態也算
    // 管理員、示範帳號、小芯的兩個測試帳號（網站測試員一、二；舊站編號 1020171、1020290）不算會員（小布 12/20 審查第 2 點）
    private const DATING = "u.deleted_at is null and u.suspended_at is null and (u.legacy_status is null or u.legacy_status = 2)"
        . " and u.is_demo = 0 and u.is_admin = 0 and (u.legacy_id is null or u.legacy_id not in (1020171, 1020290))";

    private const ACTIVE = self::DATING . ' and u.last_login_at >= now() - interval 365 day';

    private const REGION = "case
 when p.live_place in ('台北市','新北市','台北縣','基隆市','桃園縣','桃園市','新竹市','新竹縣','宜蘭縣') then '北部'
 when p.live_place in ('苗栗縣','台中市','台中縣','彰化縣','南投縣','雲林縣') then '中部'
 when p.live_place in ('嘉義市','嘉義縣','台南市','台南縣','高雄市','高雄縣','屏東縣') then '南部'
 when p.live_place in ('花蓮縣','台東縣') then '東部'
 when p.live_place in ('澎湖縣','金門縣','連江縣') then '離島'
 when p.live_place in ('香港','澳門') then '港澳'
 when p.live_place = '中國大陸' then '中國大陸'
 when p.live_place = '' or p.live_place is null then '沒填'
 else '其他海外' end";

    public const REGIONS = ['北部', '中部', '南部', '東部', '離島', '港澳', '中國大陸', '其他海外', '沒填'];

    // 婚姻固定四類、固定順序（小雙 12/22 跨模型審必修）：不照資料庫有什麼就列什麼，
    // 免得 0→1 人時多出一列、稀有值（已婚、舊資料字串）成為列名、少數格的排序洩漏大小
    public const MARITALS = ['未婚', '離婚', '喪偶', '其他或沒填'];

    public const AGE_BANDS = ['29 歲以下', '30～39 歲', '40～49 歲', '50～59 歲', '60 歲以上'];

    private const AGE_BAND = "case when a < 30 then '29 歲以下' when a < 40 then '30～39 歲' when a < 50 then '40～49 歲' when a < 60 then '50～59 歲' else '60 歲以上' end";

    // 兩個人都是男或女、而且不同性別（異性之間的禮物）
    private const OPPOSITE = "ps.gender in ('男','女') and pr.gender in ('男','女') and ps.gender <> pr.gender";

    /** 算一次全部數字（排程用；正式庫約 15 秒） */
    public static function compute(): array
    {
        $at = now(); // 年份和「哪一天算的」都看這一刻，算到一半跨年、跨日也不會對不上
        $one = fn (string $sql) => (array) (DB::selectOne($sql) ?? []);
        $all = fn (string $sql) => array_map(fn ($r) => (array) $r, DB::select($sql));
        $byGender = function (array $rows, string $key = 'g'): array {
            $out = [];
            foreach ($rows as $r) {
                if (in_array($r[$key], ['男', '女'], true)) {
                    $out[$r[$key] === '男' ? 'm' : 'f'] = $r;
                }
            }

            return $out;
        };
        $age = "(year(now()) - cast(p.birth_year as signed))";

        $m = $byGender($all("select p.gender g, count(*) n,
                sum(p.photo_path is not null and p.photo_status = 'approved') photo,
                sum(u.phone_verified_at >= now() - interval 12 month) phone,
                sum(p.church <> '') church
            from users u join profiles p on p.user_id = u.id where " . self::ACTIVE . ' group by p.gender'));
        $members = ['m' => (int) ($m['m']['n'] ?? 0), 'f' => (int) ($m['f']['n'] ?? 0)];
        $members['total'] = $members['m'] + $members['f'];
        foreach (['photo', 'phone', 'church'] as $k) {
            $members[$k] = ['m' => (int) ($m['m'][$k] ?? 0), 'f' => (int) ($m['f'][$k] ?? 0)];
        }

        $logins = $one("select sum(u.last_login_at >= now() - interval 7 day) d7, sum(u.last_login_at >= now() - interval 30 day) d30,
                sum(u.last_login_at >= now() - interval 90 day) d90, sum(u.last_login_at >= now() - interval 365 day) d365
            from users u join profiles p on p.user_id = u.id where " . self::DATING . " and p.gender in ('男','女')");

        $ageRows = $all("select band, sum(g = '男') m, sum(g = '女') f from (select p.gender g, " . str_replace('a <', "$age <", self::AGE_BAND) . " band
            from users u join profiles p on p.user_id = u.id where " . self::ACTIVE . " and p.birth_year > 1900 and p.gender in ('男','女')) t group by band");
        $ageAvg = $byGender($all("select p.gender g, round(avg($age), 1) a from users u join profiles p on p.user_id = u.id
            where " . self::ACTIVE . ' and p.birth_year > 1900 group by p.gender'));

        $regionRows = $all('select r, count(*) n from (select ' . self::REGION . " r from users u join profiles p on p.user_id = u.id
            where " . self::ACTIVE . " and p.gender in ('男','女')) t group by r");
        $maritalMap = collect($all("select case when p.marital = '未婚' then '未婚' when p.marital = '離婚' then '離婚' when p.marital = '喪偶' then '喪偶' else '其他或沒填' end k, count(*) n
            from users u join profiles p on p.user_id = u.id where " . self::ACTIVE . " and p.gender in ('男','女') group by k"))->keyBy('k');

        $from = $at->year - self::YEARS_BACK;
        $gy = collect($all("select year(sent_on) y, count(*) gifts, count(distinct sender_id) senders from gifts where sent_on >= '$from-01-01' group by y"))->keyBy('y');
        $ny = collect($all("select year(created_at) y, count(*) notes from notes where created_at >= '$from-01-01' group by y"))->keyBy('y');
        $yearly = [];
        for ($y = $from; $y <= $at->year; $y++) {
            $yearly[] = ['year' => $y, 'gifts' => (int) ($gy[$y]['gifts'] ?? 0), 'notes' => (int) ($ny[$y]['notes'] ?? 0), 'senders' => (int) ($gy[$y]['senders'] ?? 0)];
        }

        // 紙條：近 24 個月、而且開了滿 14 天的話題（主題那一張 id = thread_id），對方有沒有回；people＝開話題的人數（前台門檻看人數）
        $noteReply = $byGender($all("select ps.gender g, count(*) n, count(distinct t.sender_id) people, round(100 * avg(t.replied), 1) pct from (
                select r.sender_id, exists(select 1 from notes x where x.thread_id = r.id and x.sender_id <> r.sender_id) replied
                from notes r where r.id = r.thread_id and r.created_at >= now() - interval 24 month
                    and r.created_at < now() - interval " . self::NOTE_WAIT_DAYS . ' day) t
            join profiles ps on ps.user_id = t.sender_id group by ps.gender'));

        // 禮物：近 24 個月、而且送出滿 30 天（對方回送的期限已過）的異性之間，對方 30 天內有沒有回送；people＝送禮人數
        $giftBack = $byGender($all("select g, count(*) n, count(distinct sender_id) people, round(100 * avg(back), 1) pct from (
                select ps.gender g, g.sender_id, exists(select 1 from gifts g2 where g2.sender_id = g.recipient_id and g2.recipient_id = g.sender_id
                    and g2.sent_on between g.sent_on and g.sent_on + interval 30 day) back
                from gifts g join profiles ps on ps.user_id = g.sender_id join profiles pr on pr.user_id = g.recipient_id
                where g.sent_on >= curdate() - interval 24 month and g.sent_on <= curdate() - interval " . self::GIFT_BACK_DAYS . ' day and ' . self::OPPOSITE . ') t group by g'));

        $gapRows = $byGender($all("select ps.gender g, count(*) n,
                round(avg(cast(pr.birth_year as signed) - cast(ps.birth_year as signed)), 1) younger,
                round(100 * avg(ps.birth_year < pr.birth_year), 1) older_pct
            from gifts g join profiles ps on ps.user_id = g.sender_id join profiles pr on pr.user_id = g.recipient_id
            where g.sent_on >= curdate() - interval 24 month and " . self::OPPOSITE . ' and ps.birth_year > 1900 and pr.birth_year > 1900
            group by ps.gender'));

        $gotRows = $all('select g, band, count(*) n, round(100 * avg(got), 1) pct from (select p.gender g, ' . str_replace('a <', "$age <", self::AGE_BAND) . " band,
                exists(select 1 from gifts x where x.recipient_id = u.id and x.sent_on >= curdate() - interval 12 month) got
            from users u join profiles p on p.user_id = u.id where " . self::ACTIVE . " and p.birth_year > 1900 and p.gender in ('男','女')) t group by g, band");

        $top10 = $byGender($all("select gender g, count(*) people, round(100 * sum(case when rk <= ceil(cnt * 0.1) then n else 0 end) / sum(n), 1) pct from (
                select pr.gender, x.n, row_number() over (partition by pr.gender order by x.n desc) rk, count(*) over (partition by pr.gender) cnt
                from (select recipient_id, count(*) n from gifts where sent_on >= curdate() - interval 12 month group by recipient_id) x
                join profiles pr on pr.user_id = x.recipient_id where pr.gender in ('男','女')) t group by gender"));

        $pref = $byGender($all("select p.gender g, count(*) n,
                round(avg(cast(p.pref_age_min as signed) - $age), 1) lo, round(avg(cast(p.pref_age_max as signed) - $age), 1) hi
            from users u join profiles p on p.user_id = u.id
            where " . self::ACTIVE . ' and p.birth_year > 1900 and p.pref_age_min > 0 and p.pref_age_max > 0 group by p.gender'));

        $cross = $one("select count(*) n, round(100 * avg(rs <> rr), 1) pct from (
                select " . str_replace('p.', 'ps.', self::REGION) . ' rs, ' . str_replace('p.', 'pr.', self::REGION) . " rr
                from gifts g join profiles ps on ps.user_id = g.sender_id join profiles pr on pr.user_id = g.recipient_id
                where g.sent_on >= curdate() - interval 24 month and " . self::OPPOSITE . ") t where rs <> '沒填' and rr <> '沒填'");

        $signups = array_map(fn ($r) => ['year' => (int) $r['y'], 'n' => (int) $r['n'], 'pct' => (float) $r['pct']],
            $all("select year(u.created_at) y, count(*) n, round(100 * avg(u.last_login_at >= now() - interval 365 day), 1) pct
                from users u where u.deleted_at is null and u.created_at is not null group by y order by y"));

        $mf = $one("select sum(ps.gender = '男') mf, sum(ps.gender = '女') fm from gifts g
            join profiles ps on ps.user_id = g.sender_id join profiles pr on pr.user_id = g.recipient_id
            where g.sent_on >= curdate() - interval 24 month and " . self::OPPOSITE);

        $pair = fn (array $rows, array $keys) => ['m' => array_map(fn ($k) => isset($rows['m'][$k]) ? (float) $rows['m'][$k] : null, array_combine($keys, $keys)),
            'f' => array_map(fn ($k) => isset($rows['f'][$k]) ? (float) $rows['f'][$k] : null, array_combine($keys, $keys))];
        $ageMap = collect($ageRows)->keyBy('band');
        $regionMap = collect($regionRows)->keyBy('r');
        $got = [];
        foreach ($gotRows as $r) {
            $got[$r['g'] === '男' ? 'm' : 'f'][$r['band']] = ['n' => (int) $r['n'], 'pct' => (float) $r['pct']];
        }

        return [
            'computed_at' => $at->toIso8601String(),
            'members' => $members,
            'logins' => array_map('intval', array_merge(['d7' => 0, 'd30' => 0, 'd90' => 0, 'd365' => 0], array_filter($logins, fn ($v) => $v !== null))),
            'age' => array_map(fn ($b) => ['band' => $b, 'm' => (int) ($ageMap[$b]['m'] ?? 0), 'f' => (int) ($ageMap[$b]['f'] ?? 0)], self::AGE_BANDS),
            'avg_age' => ['m' => isset($ageAvg['m']) ? (float) $ageAvg['m']['a'] : null, 'f' => isset($ageAvg['f']) ? (float) $ageAvg['f']['a'] : null],
            'region' => array_map(fn ($r) => ['name' => $r, 'n' => (int) ($regionMap[$r]['n'] ?? 0)], self::REGIONS),
            'marital' => array_map(fn ($k) => ['name' => $k, 'n' => (int) ($maritalMap[$k]['n'] ?? 0)], self::MARITALS),
            'yearly' => $yearly,
            'note_reply' => $pair($noteReply, ['n', 'people', 'pct']),
            'gift_back' => $pair($giftBack, ['n', 'people', 'pct']),
            'gift_direction' => ['mf' => (int) ($mf['mf'] ?? 0), 'fm' => (int) ($mf['fm'] ?? 0)],
            'age_gap' => $pair($gapRows, ['n', 'younger', 'older_pct']),
            'got_gift' => $got,
            'top10' => $pair($top10, ['people', 'pct']),
            'pref' => $pair($pref, ['n', 'lo', 'hi']),
            'cross_region' => ['n' => (int) ($cross['n'] ?? 0), 'pct' => isset($cross['pct']) ? (float) $cross['pct'] : null],
            'signups' => $signups,
            'love_stories' => (int) DB::table('love_stories')->where('status', 'approved')->count(),
        ];
    }

    /**
     * $public＝true（每月最後一天 23:50 那次）才換前台那份；其他時候只更新後台，月底當天多留一份備用。
     * 任何一個檔沒寫好就丟 RuntimeException，原本的檔不會動到。
     */
    public static function snapshot(bool $public = false): array
    {
        $data = self::compute();
        $day = self::day($data);
        self::write(self::FILE, $data);

        $open = array_intersect_key($data, array_flip(self::PUBLIC_KEYS));
        if ($day->isLastOfMonth()) {
            self::write(self::monthEndFile($day), $open);
            self::pruneMonthEnds();
        }
        if ($public) {
            self::write(self::PUBLIC_FILE, $open);
        }

        return $data;
    }

    /**
     * 一次只讓一支指令算數字、換檔（小鹿 1/1 第三輪第 2 點）。用檔案鎖：程式中途被砍，系統會自己放開，不會卡住之後的排程。
     * 等 $wait 秒還輪不到就丟 RuntimeException，什麼都不動。
     */
    public static function locked(callable $work, ?int $wait = null): mixed
    {
        $wait ??= (int) config('loveuno.stats_lock_wait', 120);
        $h = @fopen(Storage::disk('local')->path(self::LOCK_FILE), 'c');
        if ($h === false) {
            throw new RuntimeException('開不了鎖檔 ' . self::LOCK_FILE);
        }
        try {
            for ($until = microtime(true) + $wait; ! flock($h, LOCK_EX | LOCK_NB); usleep(200000)) {
                if (microtime(true) >= $until) {
                    throw new RuntimeException("另一支現況統計還在跑，等了 {$wait} 秒，這次不跑");
                }
            }

            return $work();
        } finally {
            fclose($h); // 關檔就放鎖；鎖檔留著（刪掉的話，兩支會各鎖各的）
        }
    }

    /**
     * 每天 05:20 先做：前台那份應該是上個月最後一天的。不是（那次沒跑到）或讀不到（檔案壞了），就用上個月底留的那份補上。
     * 回 null＝本來就好好的、true＝補好了、false＝沒有上個月底的數字可以補（前台維持原樣，要通知人）；補的時候寫不進去丟 RuntimeException
     */
    public static function publishMissed(): ?bool
    {
        $want = now()->startOfMonth()->subDay();
        $public = self::latestPublic();
        if ($public !== null && self::day($public)->toDateString() >= $want->toDateString()) {
            return null;
        }
        $kept = self::read(self::monthEndFile($want));
        if ($kept === null || self::day($kept)->toDateString() !== $want->toDateString()) {
            return false;
        }
        self::write(self::PUBLIC_FILE, array_intersect_key($kept, array_flip(self::PUBLIC_KEYS)));

        return true;
    }

    public static function monthEndFile(\DateTimeInterface $day): string
    {
        return self::MONTH_END_PREFIX . $day->format('Y-m') . '.json';
    }

    private static function pruneMonthEnds(): void
    {
        $disk = Storage::disk('local');
        $files = array_values(array_filter($disk->files(), fn ($f) => preg_match('/^' . self::MONTH_END_PREFIX . '\d{4}-\d{2}\.json$/', $f)));
        rsort($files); // 檔名是年月，倒排就是新的在前
        foreach (array_slice($files, self::MONTH_END_KEEP) as $old) {
            $disk->delete($old);
        }
    }

    /** 這份數字是哪一天算的（網站時區） */
    private static function day(array $data): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($data['computed_at'])->timezone(config('app.timezone'));
    }

    /**
     * 存一份數字：先寫暫存檔、讀回來一樣，才換掉正式的那個（同一個資料夾改名，不會有人讀到寫一半的）。
     * 暫存檔每次名字不一樣，兩支同時寫也不會寫到同一個；出錯只刪自己這次的。
     * 內容不完整、轉不成 JSON、磁碟滿、權限設不成、換不過去，都丟 RuntimeException，原本的檔照舊。
     */
    private static function write(string $file, array $data): void
    {
        if (! self::validFor($file, $data)) {
            throw new RuntimeException("{$file}：算出來的數字不完整，沒有存");
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new RuntimeException("{$file}：轉不成 JSON（" . json_last_error_msg() . '），沒有存');
        }
        $disk = Storage::disk('local');
        $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $why = match (true) {
            ! $disk->put($tmp, $json) || $disk->get($tmp) !== $json => '寫不進去',
            ! self::readable($disk->path($tmp)) => '檔案權限設不成 0664',
            ! $disk->move($tmp, $file) => '換不過去',
            default => null,
        };
        if ($why !== null) {
            $disk->delete($tmp);
            throw new RuntimeException("{$file}：{$why}，沒有換");
        }
    }

    /** 排程是 ubuntu、網站是 www-data：不受當時的 umask 影響，要網站讀得到才可以換上去。設完再看一次是不是真的 */
    private static function readable(string $path): bool
    {
        if (! @chmod($path, 0664)) {
            return false;
        }
        clearstatcache(true, $path);

        return (@fileperms($path) & 0777) === 0664;
    }

    /** 讀一份存好的數字；沒有檔案、內容壞掉、少欄位、型別不對都回 null（前台、後台、月底備份同一套） */
    private static function read(string $file): ?array
    {
        $disk = Storage::disk('local');
        $data = $disk->exists($file) ? json_decode((string) $disk->get($file), true) : null;

        return is_array($data) && self::validFor($file, $data) ? $data : null;
    }

    /** 後台那份（FILE）多驗後台才有的欄位；前台那份和月底備份只有公開欄位 */
    private static function validFor(string $file, array $d): bool
    {
        return self::valid($d) && ($file !== self::FILE || self::validAdmin($d));
    }

    /**
     * 公開欄位（PUBLIC_KEYS）都在、型別都對：頁面直接拿來畫，少一個就會變成錯誤頁。
     * 年齡、地區、婚姻的列要跟固定的分類一模一樣（名稱、順序、列數），每年總數要剛好是算的那年和前 4 年；
     * 少一列的話，次要遮蔽會遮錯格（小鹿 1/1 第三輪第 1 點）
     */
    private static function valid(array $d): bool
    {
        $count = fn ($v) => is_int($v) && $v >= 0;
        // $want＝那一欄照順序應該有的值
        $rows = function ($list, string $key, array $want, array $counts) use ($count): bool {
            if (! is_array($list) || ! array_is_list($list) || count($list) !== count($want)) {
                return false;
            }
            foreach ($list as $i => $r) {
                if (! is_array($r) || ($r[$key] ?? null) !== $want[$i]) {
                    return false;
                }
                foreach ($counts as $k) {
                    if (! $count($r[$k] ?? null)) {
                        return false;
                    }
                }
            }

            return true;
        };
        $m = $d['members'] ?? null;

        if (! is_string($d['computed_at'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $d['computed_at']) !== 1 || strtotime($d['computed_at']) === false) {
            return false;
        }
        $year = self::day($d)->year;

        return is_array($m) && $count($m['m'] ?? null) && $count($m['f'] ?? null) && ($m['total'] ?? null) === $m['m'] + $m['f']
            && $rows($d['age'] ?? null, 'band', self::AGE_BANDS, ['m', 'f'])
            && $rows($d['region'] ?? null, 'name', self::REGIONS, ['n'])
            && $rows($d['marital'] ?? null, 'name', self::MARITALS, ['n'])
            && $rows($d['yearly'] ?? null, 'year', range($year - self::YEARS_BACK, $year), ['gifts', 'notes', 'senders'])
            && $count($d['love_stories'] ?? null);
    }

    /** 後台頁（admin/stats）和經營提醒直接拿來用的欄位：少一個後台就會變成錯誤頁 */
    private static function validAdmin(array $d): bool
    {
        $count = fn ($v) => is_int($v) && $v >= 0;
        $num = fn ($v) => $v === null || is_int($v) || is_float($v); // 沒有樣本時是 null
        // $d[$key] 底下弟兄、姊妹各有這些欄
        $pair = function ($v, array $keys, callable $ok): bool {
            foreach (['m', 'f'] as $g) {
                foreach ($keys as $k) {
                    if (! is_array($v[$g] ?? null) || ! array_key_exists($k, $v[$g]) || ! $ok($v[$g][$k])) {
                        return false;
                    }
                }
            }

            return true;
        };
        $has = function ($v, array $keys, callable $ok): bool {
            foreach ($keys as $k) {
                if (! is_array($v) || ! array_key_exists($k, $v) || ! $ok($v[$k])) {
                    return false;
                }
            }

            return true;
        };
        foreach (['photo', 'phone', 'church'] as $k) {
            if (! $has($d['members'][$k] ?? null, ['m', 'f'], $count)) {
                return false;
            }
        }
        foreach (['note_reply' => ['n', 'people', 'pct'], 'gift_back' => ['n', 'people', 'pct'], 'age_gap' => ['n', 'younger', 'older_pct'],
            'top10' => ['people', 'pct'], 'pref' => ['n', 'lo', 'hi']] as $k => $keys) {
            if (! $pair($d[$k] ?? null, $keys, $num)) {
                return false;
            }
        }
        // 收過禮物的比例：沒有人的年齡層本來就不會有那一列
        if (! is_array($d['got_gift'] ?? null)) {
            return false;
        }
        foreach ($d['got_gift'] as $bands) {
            foreach (is_array($bands) ? $bands : [null] as $r) {
                if (! $has($r, ['n'], $count) || ! $has($r, ['pct'], fn ($v) => $v !== null && $num($v))) {
                    return false;
                }
            }
        }
        if (! is_array($d['signups'] ?? null) || ! array_is_list($d['signups'])) {
            return false;
        }
        foreach ($d['signups'] as $r) {
            if (! $has($r, ['year', 'n'], $count) || ! $has($r, ['pct'], fn ($v) => $v !== null && $num($v))) {
                return false;
            }
        }

        return $has($d['logins'] ?? null, ['d7', 'd30', 'd90', 'd365'], $count)
            && $has($d['avg_age'] ?? null, ['m', 'f'], $num)
            && $has($d['gift_direction'] ?? null, ['mf', 'fm'], $count)
            && $has($d['cross_region'] ?? null, ['n', 'pct'], $num);
    }

    /** 前台用：最近一次月底的公開那份（只有 PUBLIC_KEYS）；還沒算過回 null */
    public static function latestPublic(): ?array
    {
        return self::read(self::PUBLIC_FILE);
    }

    /** 最近一次排程算好的數字；還沒算過回 null */
    public static function latest(): ?array
    {
        return self::read(self::FILE);
    }

    /** 前台用：四捨五入到 5 的倍數（已經確定不少於 10 才會用到，結果也不會少於 10） */
    public static function shown(int $n): string
    {
        return number_format(self::ROUND_TO * (int) round($n / self::ROUND_TO));
    }

    /** 前台用：少於 10 人不顯示確切數字，其他取到 5 的倍數 */
    public static function cell(?int $n): string
    {
        return ($n ?? 0) < self::MIN_CELL ? '少於 ' . self::MIN_CELL : self::shown((int) $n);
    }

    /** 這個前台字是被遮的（不是數字） */
    public static function hidden(string $text): bool
    {
        return str_starts_with($text, '少於') || $text === self::SECONDARY || $text === '—';
    }

    /**
     * 前台用：一組加起來等於公開總數的格子（地區、婚姻、弟兄／姊妹）。只遮一格的話，總數減掉其他格就算得出來，
     * 所以只有一格少於 10 時，連最小的另一格一起遮（次要遮蔽）。回傳跟輸入同樣的 key，值是要顯示的字：
     * 本身少於 10 的寫「少於 10」，次要遮蔽的寫「不公開」（它其實不少於 10，小鹿 12/20），其他取到 5 的倍數。
     *
     * @param  array<array-key,int>  $ns
     * @return array<array-key,string>
     */
    public static function cells(array $ns): array
    {
        $hide = array_map(fn ($n) => $n < self::MIN_CELL, $ns);
        if (count($ns) > 1 && count(array_filter($hide)) === 1) {
            $rest = array_filter($ns, fn ($n, $k) => ! $hide[$k], ARRAY_FILTER_USE_BOTH);
            $hide[array_search(min($rest), $rest, true)] = true;
        }
        $out = [];
        foreach ($ns as $k => $n) {
            $out[$k] = ! $hide[$k] ? self::shown($n) : ($n < self::MIN_CELL ? '少於 ' . self::MIN_CELL : self::SECONDARY);
        }

        return $out;
    }

    /** 前台用：比例的分母少於 10 不顯示 */
    public static function pct(?float $pct, ?int $base): string
    {
        return $pct === null || ($base ?? 0) < self::MIN_CELL ? '—' : rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%';
    }

    /** 後台的經營提醒：照數字自動產生，門檻在上面的 REMIND */
    public static function reminders(array $s): array
    {
        $out = [];
        $mem = $s['members'];
        $rate = fn (int $a, int $b) => $b > 0 ? round(100 * $a / $b) : null;
        $pm = $rate($mem['phone']['m'], $mem['m']);
        $pf = $rate($mem['phone']['f'], $mem['f']);
        $lim = self::REMIND['phone_pct'];
        if (($pm !== null && $pm < $lim) || ($pf !== null && $pf < $lim)) {
            $who = implode('、', array_filter([$pm !== null ? "男生 {$pm}%" : null, $pf !== null ? "女生 {$pf}%" : null]));
            $out[] = "手機認證還有效的只有{$who}（低於 " . ($lim / 10) . ' 成）。新版要手機認證才能用會員功能，請用公告或簡訊提醒會員重新認證，不然正式上線後活躍會員會掉一大截。';
        }
        $young = $s['age'][0]['m'] + $s['age'][0]['f'];
        $ageTotal = array_sum(array_map(fn ($a) => $a['m'] + $a['f'], $s['age']));
        if ($ageTotal > 0 && $young / $ageTotal < self::REMIND['young_share']) {
            $out[] = '29 歲以下的活躍交友會員只有 ' . $young . ' 人（佔 ' . round(100 * $young / $ageTotal) . '%，低於 1 成），年輕族群要另外經營（教會青年團契、校園）。';
        }
        $gm = $s['gift_back']['m']['pct'] ?? null;
        $gf = $s['gift_back']['f']['pct'] ?? null;
        if ($gm !== null && $gf !== null && $gf >= self::REMIND['gift_back_ratio'] * $gm) {
            $out[] = "女生主動送禮，30 天內收到回禮的有 {$gf}%，是男生（{$gm}%）的 1.5 倍以上。可以在新版放「主動打個招呼」的提示，鼓勵姊妹先開口。";
        }
        $tf = $s['top10']['f']['pct'] ?? null;
        if ($tf !== null && $tf >= self::REMIND['top10_pct']) {
            $out[] = "收禮最多的前 10% 女生拿走了 {$tf}% 的禮物（4 成以上），曝光很集中。推薦名單可以輪替、讓新會員和較少被看見的人也排得到前面。";
        }
        $ym = $s['got_gift']['m']['29 歲以下'] ?? null;
        if ($ym !== null && $ym['n'] >= self::MIN_CELL && $ym['pct'] < self::REMIND['young_got_pct']) {
            $out[] = "29 歲以下的男生，一年內收過禮物的只有 {$ym['pct']}%（不到 4 成），很容易覺得沒人理而離開。可以考慮給新會員的見面禮、或推薦給年齡相近的姊妹。";
        }
        $y = $s['yearly'];
        if (count($y) >= 2) {
            [$prev, $cur] = [$y[count($y) - 2], $y[count($y) - 1]];
            if ($prev['gifts'] > 0 && $cur['gifts'] < self::REMIND['yearly_drop'] * $prev['gifts'] * (int) date('z') / 365) {
                $out[] = "今年到目前的禮物 {$cur['gifts']} 份，照天數換算比去年（{$prev['gifts']} 份）少 2 成以上，互動在下滑，可以安排活動或公告帶動。";
            }
        }

        return $out;
    }
}
