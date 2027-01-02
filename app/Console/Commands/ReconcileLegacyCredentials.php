<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 正式切換前對帳（只讀）：公測期間在舊站改過密碼、email 的會員（Asana 1221265817500786；小布 12/23 審切換手冊 §五-5）。
// 起因：legacy:import-export --update-from-legacy 增量不動 email、密碼（ImportLegacyExport.php 241 行），
// 已搬過的會員之後在舊站改的密碼、email 都不會到新版，1/1 用現在的密碼登不進去。
//
// 舊站明文不進這一端（小布 12/24 審 9e46698 第 2 項）：分兩段，整段由 tools/reconcile-credentials.sh 串起來
//   1. --export=檔：匯出「舊站編號、新版雜湊、sha256(新版 email)」（檔案 600）
//   2. tools/legacy_verify_credentials.php 在舊站那一端 password_verify，只帶回編號與結果代碼
//   3. --result=檔：讀結果，用 beta_audits 分辨「新版改過」還是「舊站改過」，只印筆數（--ids 才印要處理那幾類的舊站編號）
// 不寫新版、不寫舊站；不印 email、密碼、雜湊。
//
// 密碼對不上時怎麼分（小布 12/24 兩輪審查）：
// 0. users 有 password_changed_at 且有值、或任何一筆紀錄帶 password_changed_at 欄 → 新版改過（欄位回滾後也認得）
// 1. 新版雜湊還是強度 10（$2y$10$）＝匯入後沒重算也沒改過（會員中心、重設、登入重算產生的都是 12）→ 🔴 舊站改過，不看紀錄
//    （也堵住 11/20～11/21 沒有 beta_audits 的兩天）
// 2. 不是 10 的才看 beta_audits。BetaChangeRecorder 把 password 濾掉，只換密碼的存檔紀錄只剩 updated_at：
//    - user:本人、欄位剛好 ['updated_at'] → 會員中心改密碼 → 新版改過
//    - 「第一筆」guest ['updated_at']、下一筆 users 紀錄是本人帶 last_login_at、而且兩筆相差 ≤ 2 秒 → 登入時框架重算（10→12，之後不會再重算）→ 不算改密碼
//      （重算與記登入在同一個請求、差不到 1 秒；忘記密碼重設後要回登入頁再打密碼，不可能 2 秒內——小布 12/24 第三輪：沒有時間條件會把「重設後登入」判成 🔴）
//    - 其他 guest ['updated_at']：當時在公測名單（或管理員）→ 忘記密碼重設 → 新版改過；
//      不在名單 → ⚠️ 分不出（名單外的人帳密對也會重算、接著被 LogoutNotInvited 登出，沒有登入紀錄）
//    - guest 帶 email_verified_at → ⚠️ 分不出忘記密碼（原本沒驗證的會順便驗證）還是點驗證信（不要求登入）
//    - 都沒有：只有登入重算 → 🔴；連重算都查不到 → ⚠️ 已是新強度但查不到原因
// 前提：beta_audits 公測整段都在（BETA_AUDIT 一直開著、BETA_AUDIT_KEEP_DAYS 沒改小）；對帳跑完才能清 beta_audits。
class ReconcileLegacyCredentials extends Command
{
    protected $signature = 'legacy:reconcile-credentials
        {--export= : 第 1 段：匯出舊站編號、新版雜湊、email sha256 到這個檔（600）}
        {--result= : 第 3 段：讀 legacy_verify_credentials.php 的輸出，分類計數}
        {--limit=0 : 只匯出前幾位（量時間用；0＝全部）}
        {--only= : 第 1 段只匯出這個檔列的舊站編號（每行第一欄；Q10 甲覆蓋前用）}
        {--write-ids= : 第 3 段把要覆蓋的名單寫到這個檔（舊站編號 TAB password｜email；600）}
        {--ids : 印出要處理那幾類的舊站編號（不印 email、密碼）}';

    protected $description = '切換前對帳（只讀）：數出公測期間在舊站改過密碼、email、新版沒跟上的會員';


    // 登入重算與記登入是同一個請求；重設密碼後再登入至少要回登入頁打一次密碼
    private const REHASH_WINDOW = 2;

    // 要處理／要人看的類別才印編號（小布 12/24 建議 5）
    private const LABELS = [
        'pw_same' => [false, '密碼：兩邊一樣'],
        'pw_legacy_empty' => [false, '密碼：舊站是空的（不比）'],
        'pw_new_changed' => [false, '密碼：對不上、新版本人改過（會員中心或忘記密碼）'],
        'pw_legacy_changed' => [true, '🔴 密碼：對不上、新版沒改過＝舊站改過'],
        'pw_legacy_changed_rehashed' => [true, '🔴 密碼：對不上、新版只有登入重算雜湊＝舊站改過'],
        'pw_ambiguous' => [true, '⚠️ 密碼：對不上、分不出是重設還是名單外登入重算（待人工）'],
        'pw_ambiguous_verify' => [true, '⚠️ 密碼：對不上、分不出是忘記密碼還是點驗證信（待人工）'],
        'pw_unexplained' => [true, '⚠️ 密碼：對不上、已是新強度但查不到原因（待人工）'],
        'pw_bad_hash' => [true, '⚠️ 密碼：新版雜湊格式不對'],
        'legacy_missing' => [true, '⚠️ 舊站已經沒有這個編號'],
        'mail_same' => [false, 'email：兩邊一樣'],
        'mail_new_changed' => [false, 'email：新版本人改過'],
        'mail_legacy_empty' => [true, '⚠️ email：舊站是空的（不能照空值蓋）'],
        'mail_legacy_changed' => [true, '🔴 email：舊站改過、新版沒跟上'],
        'mail_legacy_taken' => [true, '🔴 email：舊站改過，但新的 email 已經是新版別的帳號（不能直接蓋）'],
    ];

    public function handle(): int
    {
        if ((bool) $this->option('export') === (bool) $this->option('result')) {
            $this->error('要給 --export=檔 或 --result=檔 其中一個（整段用 tools/reconcile-credentials.sh 跑）。');

            return self::FAILURE;
        }

        return $this->option('export') ? $this->export((string) $this->option('export')) : $this->classify((string) $this->option('result'));
    }

    private function export(string $path): int
    {
        if (file_exists($path) && filesize($path) > 0) {
            $this->error('匯出檔已經存在而且不是空的，不覆蓋。');

            return self::FAILURE;
        }
        touch($path);
        chmod($path, 0600);
        $fh = fopen($path, 'w');
        $limit = max(0, (int) $this->option('limit'));
        $n = 0;
        $only = null;
        if ($this->option('only')) {
            $lines = @file((string) $this->option('only'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                $this->error('讀不到 --only 的檔。');

                return self::FAILURE;
            }
            $only = array_flip(array_map(fn ($l) => (int) explode("\t", $l)[0], $lines));
        }
        $q = DB::table('users')->whereNotNull('legacy_id')->whereNull('deleted_at')->select('id', 'legacy_id', 'email', 'password');
        foreach ($q->lazyById(500) as $u) {
            if ($limit > 0 && $n >= $limit) {
                break;
            }
            if ($only !== null && ! isset($only[(int) $u->legacy_id])) {
                continue;
            }
            fwrite($fh, sprintf("%d\t%s\t%s\n", $u->legacy_id, str_replace(["\t", "\n"], '', (string) $u->password), hash('sha256', mb_strtolower(trim((string) $u->email)))));
            $n++;
        }
        fclose($fh);
        $this->info("已匯出 {$n} 位（檔案權限 600，用完請刪）");

        return self::SUCCESS;
    }

    private function classify(string $path): int
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            $this->error('讀不到結果檔。');

            return self::FAILURE;
        }
        $rows = [];
        foreach ($lines as $line) {
            $f = explode("\t", $line);
            if (count($f) !== 4 || ! ctype_digit($f[0])) {
                $this->error('結果檔格式不對。');

                return self::FAILURE;
            }
            $rows[(int) $f[0]] = $f;
        }

        $buckets = array_fill_keys(array_keys(self::LABELS), []);
        // 新版所有 email 的 sha256 → 使用者編號（判斷舊站的新 email 有沒有被別的帳號占用）
        $mailOwner = [];
        foreach (DB::table('users')->select('id', 'email')->lazyById(1000) as $u) {
            $mailOwner[hash('sha256', mb_strtolower(trim((string) $u->email)))] = (int) $u->id;
        }
        $hasChangedAt = Schema::hasColumn('users', 'password_changed_at');
        $cost10WithChange = 0;

        foreach (array_chunk(array_keys($rows), 500) as $lids) {
            $users = DB::table('users')->whereIn('legacy_id', $lids)->whereNull('deleted_at')
                ->select(array_merge(['id', 'legacy_id', 'beta_invited_at', 'is_admin', DB::raw('LEFT(password, 7) AS hash_prefix')], $hasChangedAt ? ['password_changed_at'] : []))->get()->keyBy('legacy_id');
            $audits = DB::table('beta_audits')->where('table_name', 'users')
                ->whereIn('record_id', $users->pluck('id')->map(fn ($v) => (string) $v)->all())
                ->orderBy('created_at')->orderBy('id')
                ->get(['record_id', 'actor', 'after', 'created_at'])->groupBy('record_id');

            foreach ($lids as $lid) {
                [, $pw, $mail, $mailSha] = $rows[$lid];
                $u = $users->get($lid);
                if ($u === null) {
                    continue; // 匯出後才註銷的
                }
                $mine = $audits->get((string) $u->id, collect());
                if ($pw === 'legacy_missing') {
                    $buckets['legacy_missing'][] = $lid;

                    continue;
                }
                $buckets[match ($pw) {
                    'same' => 'pw_same',
                    'legacy_empty' => 'pw_legacy_empty',
                    'bad_hash' => 'pw_bad_hash',
                    default => $this->passwordChange($u, $mine, $hasChangedAt),
                }][] = $lid;
                // 前提檢查（小布 12/24 第三輪建議 8）：強度 10 卻有本人或 guest 只換密碼的紀錄 → 公測有一段強度不是 12，「強度 10 直接 🔴」不成立
                if ($u->hash_prefix === '$2y$10$' && $mine->contains(fn ($r) => ($r->actor === "user:{$u->id}" || $r->actor === 'guest') && self::keys($r) === ['updated_at'])) {
                    $cost10WithChange++;
                }

                if ($mail === 'same') {
                    $buckets['mail_same'][] = $lid;
                } elseif ($mail === 'legacy_empty') {
                    $buckets['mail_legacy_empty'][] = $lid;
                } elseif ($mine->contains(fn ($r) => $r->actor === "user:{$u->id}" && in_array('email', self::keys($r), true))) {
                    $buckets['mail_new_changed'][] = $lid;
                } elseif (isset($mailOwner[$mailSha]) && $mailOwner[$mailSha] !== (int) $u->id) {
                    $buckets['mail_legacy_taken'][] = $lid;
                } else {
                    $buckets['mail_legacy_changed'][] = $lid;
                }
            }
        }

        $this->info(sprintf('對帳（只讀）：%d 位', count($rows)));
        $this->line(sprintf('  前提檢查・強度 10 卻有只換密碼紀錄：%d%s', $cost10WithChange, $cost10WithChange === 0 ? '（應為 0，OK）' : '（🔴 不是 0：公測有一段雜湊強度不是 12，「強度 10 直接判舊站改過」不成立，🔴 名單要人工複查、先不要覆蓋）'));
        foreach (self::LABELS as $k => [$showIds, $label]) {
            $n = count($buckets[$k]);
            $this->line(sprintf('  %s：%d', $label, $n));
            if ($showIds && $this->option('ids') && $n > 0) {
                $this->line('    ' . implode(', ', $buckets[$k]));
            }
        }

        if ($this->option('write-ids')) {
            // 先寫 .part 再改名（小布 12/24 apply 第 4 項：中途失敗不要留半份名單）
            $f = (string) $this->option('write-ids');
            $part = "{$f}.part";
            touch($part);
            chmod($part, 0600);
            $lines = [];
            foreach (['pw_legacy_changed', 'pw_legacy_changed_rehashed'] as $k) {
                foreach ($buckets[$k] as $lid) {
                    $lines[] = "{$lid}\tpassword";
                }
            }
            foreach ($buckets['mail_legacy_changed'] as $lid) {
                $lines[] = "{$lid}\temail";
            }
            file_put_contents($part, $lines ? implode("\n", $lines) . "\n" : '');
            rename($part, $f);
            $this->line(sprintf('要覆蓋的名單 %d 行寫到 --write-ids 的檔（待人工、email 被占用、舊站空的不列）', count($lines)));
        }

        return self::SUCCESS;
    }

    private static function keys(object $r): array
    {
        return array_keys(json_decode((string) $r->after, true) ?: []);
    }

    // 密碼對不上：新版改過 → pw_new_changed；🔴 → pw_legacy_changed(_rehashed)；分不出 → ⚠️ 那幾類（規則見檔頭）
    private function passwordChange(object $u, \Illuminate\Support\Collection $mine, bool $hasChangedAt): string
    {
        if (($hasChangedAt && $u->password_changed_at !== null) || $mine->contains(fn ($r) => in_array('password_changed_at', self::keys($r), true))) {
            return 'pw_new_changed';
        }
        if ($u->hash_prefix === '$2y$10$') {
            return 'pw_legacy_changed';
        }
        $self = "user:{$u->id}";
        $rows = $mine->values();
        $firstGuest = true;
        $rehashed = $ambiguous = $ambiguousVerify = false;
        foreach ($rows as $i => $r) {
            // 久未登入藏起來的人驗證信箱時，會一起記「重新出現」這一欄（User::booted）；看的是信箱，這欄不算
            $keys = array_values(array_diff(self::keys($r), ['legacy_dormant_hidden']));
            sort($keys);
            if ($r->actor === $self && $keys === ['updated_at']) {
                return 'pw_new_changed'; // 會員中心改密碼
            }
            if ($r->actor !== 'guest') {
                continue;
            }
            if ($keys === ['email_verified_at', 'updated_at']) {
                $ambiguousVerify = true;

                continue;
            }
            if ($keys !== ['updated_at']) {
                continue;
            }
            $next = $rows[$i + 1] ?? null;
            if ($firstGuest && $next !== null && $next->actor === $self && in_array('last_login_at', self::keys($next), true)
                && strtotime((string) $next->created_at) - strtotime((string) $r->created_at) <= self::REHASH_WINDOW) {
                $rehashed = true;
                $firstGuest = false;

                continue;
            }
            $firstGuest = false;
            $at = strtotime((string) $r->created_at);
            $invited = ! empty($u->is_admin) || ($u->beta_invited_at !== null && strtotime((string) $u->beta_invited_at) <= $at);
            if ($invited) {
                return 'pw_new_changed'; // 忘記密碼重設
            }
            $ambiguous = true;
        }

        return match (true) {
            $ambiguousVerify => 'pw_ambiguous_verify',
            $ambiguous => 'pw_ambiguous',
            $rehashed => 'pw_legacy_changed_rehashed',
            default => 'pw_unexplained',
        };
    }
}
