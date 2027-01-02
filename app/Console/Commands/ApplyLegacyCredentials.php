<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

// Q10 甲：照舊站覆蓋公測期間在舊站改過的密碼、email（Asana 1221265817500786；小布 12/24 複審切換手冊第 1 項、12/24 審 4bbec9d）。
// 只在熊叔叔選甲時用；舊站凍結後由 tools/reconcile-credentials.sh --prepare=<目錄> 產兩個輸入檔，接著立刻跑這支：
//   名單（reconcile --write-ids）：舊站編號 TAB password｜email —— 只有 🔴 那幾類；待人工、email 被占用、舊站空的不在裡面
//   覆蓋檔（legacy_verify_credentials.php --emit）：舊站編號、匯出時的新版雜湊、匯出時的新版 email sha256、舊站明文的新雜湊、舊站 email、舊站 status
// 規則：
// - 預設只試算（dry-run），印各類筆數；--apply 才寫，而且要 --expect=<試算的「會改」筆數>，對不上不寫
// - 兩個輸入檔：編號要完全相同、修改時間相差 ≤ 5 分鐘、距今 ≤ --input-max-age 分鐘，不然不跑（避免拿到上一輪的覆蓋檔）
// - --apply 前檢查備份：--backup-dir 裡最新的 <庫名>-*.sql.gz 要在 --backup-max-age 分鐘內（tools/backup-db.sh 的檔名）
// - 只動名單上的人、只動名單寫的那一欄；匯出之後新版又變了（雜湊或 email sha256 對不上）、在新版註銷、
//   有 password_changed_at、新 email 已被別人用、名單裡兩位要改成同一個 email、格式不對 → 略過並計數
// - 寫入在一個交易裡：每位 lockForUpdate 重讀再比一次，UPDATE 的 WHERE 再帶匯出時的雜湊／email（樂觀鎖），
//   影響列數不是 1 就整批 rollback 並印原因
// - 寫入前把改前的值寫成 600 檔（--undo-dir，預設跟資料庫備份同目錄），印還原指令；--restore=<檔> 照它還原
// - 換密碼：password、remember_token（其他 session 一起失效）、updated_at
// - 換 email：照 EmailChangeController 清退信標記與 email_pending、刪舊新兩個 email 的 password_reset_tokens；
//   email_verified_at 照舊站 status：舊站算一般會員（2、4、6…）→ now()，沒啟用或停權 → null
// - 直接寫 users（不經 Eloquent：不排回寫，值本來就來自舊站）；beta_audits 另記一筆 actor=console、只寫 {"credentials_from_legacy": 種類}，不放值
// - 只印筆數，不印 email、雜湊（--ids 印略過的舊站編號）
class ApplyLegacyCredentials extends Command
{
    protected $signature = 'legacy:apply-credentials
        {list? : 名單檔（reconcile --write-ids）}
        {emit? : 覆蓋檔（legacy_verify_credentials.php --emit）}
        {--apply : 真的寫入（預設只試算）}
        {--expect= : --apply 時必填：試算「會改」的筆數}
        {--backup-dir=/home/ubuntu/backups/loveuno2026 : tools/backup-db.sh 的備份目錄}
        {--backup-max-age=120 : 備份最多幾分鐘前}
        {--input-max-age=120 : 名單與覆蓋檔最多幾分鐘前產的}
        {--undo-dir= : 改前值檔放哪裡（預設 --backup-dir）}
        {--restore= : 照改前值檔還原（一樣預設試算，--apply --expect=N 才寫）}
        {--ids : 印略過的舊站編號}';

    protected $description = 'Q10 甲：照舊站覆蓋公測期間在舊站改過的密碼、email（預設只試算）';

    private const PW_COLS = ['password', 'remember_token', 'updated_at'];

    private const MAIL_COLS = ['email', 'email_verified_at', 'email_bounced_at', 'email_bounce_reason', 'email_pending', 'updated_at'];

    public function handle(): int
    {
        if ($this->option('restore')) {
            return $this->restore((string) $this->option('restore'));
        }
        $listPath = (string) $this->argument('list');
        $emitPath = (string) $this->argument('emit');
        $list = $this->readTsv($listPath, 2);
        $emit = $this->readTsv($emitPath, 6);
        if ($list === null || $emit === null) {
            $this->error('名單檔或覆蓋檔讀不到、或格式不對。');

            return self::FAILURE;
        }
        if (($why = $this->inputsMismatch($listPath, $emitPath, $list, $emit)) !== null) {
            $this->error("{$why}，不跑。請重跑 tools/reconcile-credentials.sh --prepare。");

            return self::FAILURE;
        }
        $emitById = [];
        foreach ($emit as $f) {
            $emitById[(int) $f[0]] = $f;
        }

        $plan = [];   // [kind, user id, 舊站編號, 新值, 匯出時雜湊, 匯出時 email sha256, 舊站 status]
        $skip = [];   // 原因 => [舊站編號]
        $hasChangedAt = Schema::hasColumn('users', 'password_changed_at');
        foreach ($list as [$lid, $kind]) {
            $lid = (int) $lid;
            $e = $emitById[$lid];
            $u = DB::table('users')->where('legacy_id', $lid)->whereNull('deleted_at')->first();
            $why = match (true) {
                ! in_array($kind, ['password', 'email'], true) => '名單欄位不對',
                $u === null => '新版沒有或已註銷',
                ! $this->unchangedSinceExport($u, $e) => '匯出之後新版又變了',
                default => null,
            };
            if ($why === null && $kind === 'password') {
                if ($hasChangedAt && $u->password_changed_at !== null) {
                    $why = '新版本人換過密碼';
                } elseif (! preg_match('/^\$2y\$\d\d\$[.\/A-Za-z0-9]{53}$/', $e[3])) {
                    $why = '舊站密碼空的或雜湊不對';
                }
            } elseif ($why === null) {
                if ($e[4] === '-' || ! filter_var($e[4], FILTER_VALIDATE_EMAIL) || mb_strlen($e[4]) > 100) {
                    $why = '舊站 email 空的或格式不對';
                } elseif ($this->mailTaken($e[4], (int) $u->id)) {
                    $why = '舊站 email 已被別的帳號用了';
                }
            }
            if ($why !== null) {
                $skip[$why][] = $lid;

                continue;
            }
            $plan[] = [$kind, (int) $u->id, $lid, $kind === 'password' ? $e[3] : $e[4], $e[1], $e[2], (int) $e[5]];
        }
        // 名單裡兩位要改成同一個 email：寫入時會撞唯一鍵整批失敗，試算就先報出來、兩位都略過（小布建議 b）
        // 比對不分大小寫（覆蓋檔的 email 已小寫，防萬一；小雙 12/24 審 PR #48 小備註 2）
        $mails = array_count_values(array_map(fn ($p) => mb_strtolower($p[3]), array_filter($plan, fn ($p) => $p[0] === 'email')));
        $plan = array_values(array_filter($plan, function ($p) use ($mails, &$skip) {
            if ($p[0] === 'email' && $mails[mb_strtolower($p[3])] > 1) {
                $skip['名單裡兩位要改成同一個 email'][] = $p[2];

                return false;
            }

            return true;
        }));

        $count = fn (string $k) => count(array_filter($plan, fn ($p) => $p[0] === $k));
        $this->info(sprintf('%s：名單 %d 行；會改密碼 %d、email %d（共 %d）', $this->option('apply') ? '寫入' : '試算（沒有寫入）', count($list), $count('password'), $count('email'), count($plan)));
        foreach ($skip as $why => $ids) {
            $this->line(sprintf('  略過・%s：%d', $why, count($ids)) . ($this->option('ids') ? '：' . implode(', ', $ids) : ''));
        }
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }
        if (($fail = $this->writeGuards(count($plan))) !== null) {
            $this->error($fail);

            return self::FAILURE;
        }

        $undo = $this->undoPath('credentials-undo');
        try {
            DB::transaction(function () use ($plan, $hasChangedAt, $undo) {
                $rows = [];
                foreach ($plan as [$kind, $id, $lid, $value, $hash, $mailSha, $status]) {
                    $cur = DB::table('users')->where('id', $id)->lockForUpdate()->first();
                    if ($cur === null || $cur->deleted_at !== null || ! $this->unchangedSinceExport($cur, [null, $hash, $mailSha])
                        || ($kind === 'password' && $hasChangedAt && $cur->password_changed_at !== null)
                        || ($kind === 'email' && $this->mailTaken($value, $id))) {
                        throw new RuntimeException("舊站編號 {$lid} 試算之後又變了");
                    }
                    $before = array_intersect_key((array) $cur, array_flip($kind === 'password' ? self::PW_COLS : self::MAIL_COLS));
                    $set = $kind === 'password'
                        ? ['password' => $value, 'remember_token' => Str::random(60), 'updated_at' => now()]
                        : ['email' => $value, 'email_verified_at' => \App\Console\Commands\ImportLegacyExport::statusKind($status) === 'active' ? now() : null,
                            'email_bounced_at' => null, 'email_bounce_reason' => '', 'email_pending' => null, 'updated_at' => now()];
                    // 樂觀鎖：WHERE 再帶匯出時的值（密碼＝匯出時雜湊；email＝剛剛鎖住、sha256 比對過的那個值）
                    $q = DB::table('users')->where('id', $id)->whereNull('deleted_at');
                    $q = $kind === 'password' ? $q->where('password', $hash) : $q->where('email', $cur->email);
                    if ($q->update($set) !== 1) {
                        throw new RuntimeException("舊站編號 {$lid} 寫入時影響列數不是 1");
                    }
                    if ($kind === 'email') {
                        DB::table('password_reset_tokens')->whereIn('email', [$cur->email, $value])->delete();
                    }
                    if (Schema::hasTable('beta_audits')) {
                        DB::table('beta_audits')->insert(['actor' => 'console', 'table_name' => 'users', 'record_id' => (string) $id, 'action' => 'updated',
                            'before' => '{}', 'after' => json_encode(['credentials_from_legacy' => $kind]), 'created_at' => now()]);
                    }
                    $rows[] = implode("\t", [$lid, $id, $kind, base64_encode(json_encode($before)), hash('sha256', $value)]);
                }
                // 改前值檔在交易提交前寫好（寫不出來就整批不寫）
                $this->writePrivate($undo, $rows ? implode("\n", $rows) . "\n" : '');
            });
        } catch (RuntimeException $e) {
            @unlink($undo);
            $this->error($e->getMessage() . '，整批沒有寫入（已 rollback）。請重跑 --prepare 再試算。');

            return self::FAILURE;
        }
        $this->info(sprintf('已寫入 %d 筆。改前的值在 %s（600）', count($plan), $undo));
        $this->line("要還原：php artisan legacy:apply-credentials --restore={$undo}（試算）→ 加 --apply --expect=" . count($plan));

        return self::SUCCESS;
    }

    // 照改前值檔還原：只還原「還是我們寫進去的值」的那幾位（之後本人又改過的不動）
    private function restore(string $path): int
    {
        $rows = $this->readTsv($path, 5);
        if ($rows === null) {
            $this->error('改前值檔讀不到、或格式不對。');

            return self::FAILURE;
        }
        $plan = [];
        $skip = [];
        foreach ($rows as [$lid, $id, $kind, $before, $afterSha]) {
            $cur = DB::table('users')->where('id', (int) $id)->first();
            $before = json_decode((string) base64_decode($before, true), true);
            if (! $this->undoRowOk($kind, $before)) {
                $skip['檔案內容不對'][] = $lid;
            } elseif ($cur === null || ! hash_equals($afterSha, hash('sha256', (string) $cur->{$kind}))) {
                $skip['寫入之後又變了（不動）'][] = $lid;
            } elseif ($kind === 'email' && $this->mailTaken((string) ($before['email'] ?? ''), (int) $id)) {
                $skip['舊 email 已被別人用（不動）'][] = $lid; // 換回去會撞唯一鍵讓整批失敗（小布 12/24 小註 1）
            } else {
                $plan[] = [(int) $id, $kind, $before, $afterSha, $lid];
            }
        }
        $this->info(sprintf('%s：還原 %d 筆', $this->option('apply') ? '寫入' : '試算（沒有寫入）', count($plan)));
        foreach ($skip as $why => $ids) {
            $this->line(sprintf('  略過・%s：%d', $why, count($ids)) . ($this->option('ids') ? '：' . implode(', ', $ids) : ''));
        }
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }
        if (($fail = $this->writeGuards(count($plan))) !== null) {
            $this->error($fail);

            return self::FAILURE;
        }
        try {
            DB::transaction(function () use ($plan) {
                foreach ($plan as [$id, $kind, $before, $afterSha, $lid]) {
                    $cur = DB::table('users')->where('id', $id)->lockForUpdate()->first();
                    if ($cur === null || ! hash_equals($afterSha, hash('sha256', (string) $cur->{$kind}))
                        || ($kind === 'email' && $this->mailTaken((string) $before['email'], $id))
                        || DB::table('users')->where('id', $id)->where($kind, $cur->{$kind})->update($before) !== 1) {
                        throw new RuntimeException("舊站編號 {$lid} 還原時又變了");
                    }
                    // 換回舊信箱：被覆蓋那個信箱（目前值）和換回去的舊信箱，兩個的重設 token 都刪，跟覆蓋時（上面 whereIn）對稱
                    // （小雙 12/24 審 PR #48 小備註 1；12/26 複審建議連舊信箱一起刪：期間別人短暫用過那個信箱留下的 token 不會跟著回來）
                    if ($kind === 'email') {
                        DB::table('password_reset_tokens')->whereIn('email', [$cur->email, (string) $before['email']])->delete();
                    }
                }
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . '，整批沒有還原（已 rollback）。');

            return self::FAILURE;
        }
        $this->info(sprintf('已還原 %d 筆。', count($plan)));

        return self::SUCCESS;
    }

    // 改前值檔的一列：欄位要跟覆蓋時存的那幾欄一模一樣（不多、不少），值只能是字串或空值
    private function undoRowOk(string $kind, mixed $before): bool
    {
        $cols = ['password' => self::PW_COLS, 'email' => self::MAIL_COLS][$kind] ?? null;
        if ($cols === null || ! is_array($before) || count($before) !== count($cols) || array_diff($cols, array_keys($before)) !== []) {
            return false;
        }
        foreach ($before as $v) {
            if ($v !== null && ! is_string($v)) {
                return false;
            }
        }

        return is_string($before[$kind]) && $before[$kind] !== '';
    }

    private function unchangedSinceExport(object $u, array $e): bool
    {
        return hash_equals((string) $e[1], (string) $u->password)
            && hash_equals((string) $e[2], hash('sha256', mb_strtolower(trim((string) $u->email))));
    }

    private function mailTaken(string $mail, int $id): bool
    {
        return DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower($mail)])->where('id', '<>', $id)->exists()
            || DB::table('users')->whereRaw('LOWER(email_pending) = ?', [mb_strtolower($mail)])->where('id', '<>', $id)->exists();
    }

    // 名單與覆蓋檔要是同一輪產的（小布 12/24 apply 第 4 項）
    private function inputsMismatch(string $listPath, string $emitPath, array $list, array $emit): ?string
    {
        $a = array_map(fn ($f) => (int) $f[0], $list);
        $b = array_map(fn ($f) => (int) $f[0], $emit);
        sort($a);
        sort($b);
        if ($a !== $b) {
            return '名單與覆蓋檔的編號不一樣';
        }
        clearstatcache();
        $tl = filemtime($listPath);
        $te = filemtime($emitPath);
        if (abs($tl - $te) > 300) {
            return '名單與覆蓋檔的修改時間相差超過 5 分鐘';
        }
        if (time() - min($tl, $te) > 60 * max(1, (int) $this->option('input-max-age'))) {
            return sprintf('輸入檔是 %d 分鐘前產的（上限 %d）', intdiv(time() - min($tl, $te), 60), (int) $this->option('input-max-age'));
        }

        return null;
    }

    private function writeGuards(int $n): ?string
    {
        if ((string) $this->option('expect') !== (string) $n) {
            return sprintf('--expect 要等於這次「會改」的筆數 %d，沒有寫入。', $n);
        }
        if (! $this->backupIsFresh()) {
            return '找不到夠新的備份（先跑 tools/backup-db.sh），沒有寫入。';
        }

        return null;
    }

    private function undoPath(string $prefix): string
    {
        $dir = rtrim((string) ($this->option('undo-dir') ?: $this->option('backup-dir')), '/');

        return sprintf('%s/%s-%s-%s.tsv', $dir, $prefix, now()->format('Ymd-His'), bin2hex(random_bytes(3)));
    }

    private function writePrivate(string $path, string $content): void
    {
        $old = umask(0077);
        try {
            if (file_put_contents($path, $content, LOCK_EX) === false || ! chmod($path, 0600)) {
                throw new RuntimeException('改前值檔寫不出來');
            }
        } finally {
            umask($old);
        }
    }

    /** @return list<list<string>>|null */
    private function readTsv(string $path, int $cols): ?array
    {
        $lines = $path === '' ? false : @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return null;
        }
        $rows = [];
        foreach ($lines as $line) {
            $f = explode("\t", $line);
            if (count($f) !== $cols || ! ctype_digit($f[0])) {
                return null;
            }
            $rows[] = $f;
        }

        return $rows;
    }

    private function backupIsFresh(): bool
    {
        $db = (string) config('database.connections.' . config('database.default') . '.database');
        $files = glob(rtrim((string) $this->option('backup-dir'), '/') . "/{$db}-*.sql.gz") ?: [];
        $newest = $files ? max(array_map('filemtime', $files)) : 0;

        return $newest > 0 && time() - $newest <= 60 * max(1, (int) $this->option('backup-max-age'));
    }
}
