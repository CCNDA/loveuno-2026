<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Q10 甲：照舊站覆蓋公測期間在舊站改過的密碼、email（Asana 1221265817500786；小布 12/24 複審切換手冊第 1 項）。
// 只在熊叔叔選甲時用；整段由 tools/reconcile-credentials.sh --apply-prepare 產兩個輸入檔：
//   名單（reconcile --write-ids）：舊站編號 TAB password｜email —— 只有 🔴 那幾類；待人工、email 被占用、舊站空的不在裡面
//   覆蓋檔（legacy_verify_credentials.php --emit）：舊站編號、匯出時的新版雜湊、匯出時的新版 email sha256、舊站明文的新雜湊、舊站 email
// 規則：
// - 預設只試算（dry-run），印各類筆數；--apply 才寫，而且要 --expect=<試算的「會改」筆數>，對不上不寫
// - --apply 前檢查備份：--backup-dir 裡最新的 <庫名>-*.sql.gz 要在 --backup-max-age 分鐘內（tools/backup-db.sh 的檔名）
// - 只動名單上的人、只動名單寫的那一欄；匯出之後新版又變了（雜湊或 email sha256 對不上）、在新版註銷、
//   有 password_changed_at、新 email 已被別人用、格式不對 → 略過並計數
// - 直接寫 users（不經 Eloquent：不記 audit、不排回寫，因為值本來就來自舊站）；換密碼時 remember_token 一起換
// - 只印筆數，不印 email、雜湊、編號以外的東西（--ids 印略過的舊站編號）
class ApplyLegacyCredentials extends Command
{
    protected $signature = 'legacy:apply-credentials
        {list : 名單檔（reconcile --write-ids）}
        {emit : 覆蓋檔（legacy_verify_credentials.php --emit）}
        {--apply : 真的寫入（預設只試算）}
        {--expect= : --apply 時必填：試算「會改」的筆數}
        {--backup-dir=/home/ubuntu/backups/loveuno2026 : tools/backup-db.sh 的備份目錄}
        {--backup-max-age=120 : 備份最多幾分鐘前}
        {--ids : 印略過的舊站編號}';

    protected $description = 'Q10 甲：照舊站覆蓋公測期間在舊站改過的密碼、email（預設只試算）';

    public function handle(): int
    {
        $list = $this->readTsv((string) $this->argument('list'), 2);
        $emit = $this->readTsv((string) $this->argument('emit'), 5);
        if ($list === null || $emit === null) {
            $this->error('名單檔或覆蓋檔讀不到、或格式不對。');

            return self::FAILURE;
        }
        $emitById = [];
        foreach ($emit as $f) {
            $emitById[(int) $f[0]] = $f;
        }

        $plan = [];   // [kind, user id, 新值]
        $skip = [];   // 原因 => [舊站編號]
        $hasChangedAt = Schema::hasColumn('users', 'password_changed_at');
        foreach ($list as [$lid, $kind]) {
            $lid = (int) $lid;
            $why = null;
            $e = $emitById[$lid] ?? null;
            $u = DB::table('users')->where('legacy_id', $lid)->whereNull('deleted_at')->first();
            if (! in_array($kind, ['password', 'email'], true)) {
                $why = '名單欄位不對';
            } elseif ($e === null) {
                $why = '覆蓋檔沒有這位';
            } elseif ($u === null) {
                $why = '新版沒有或已註銷';
            } elseif (! hash_equals($e[1], (string) $u->password) || ! hash_equals($e[2], hash('sha256', mb_strtolower(trim((string) $u->email))))) {
                $why = '匯出之後新版又變了';
            } elseif ($kind === 'password') {
                if ($hasChangedAt && $u->password_changed_at !== null) {
                    $why = '新版本人換過密碼';
                } elseif (! preg_match('/^\$2y\$\d\d\$[.\/A-Za-z0-9]{53}$/', $e[3])) {
                    $why = '舊站密碼空的或雜湊不對';
                } else {
                    $plan[] = ['password', (int) $u->id, $e[3]];
                }
            } else {
                $mail = $e[4];
                if ($mail === '-' || ! filter_var($mail, FILTER_VALIDATE_EMAIL) || mb_strlen($mail) > 100) {
                    $why = '舊站 email 空的或格式不對';
                } elseif (DB::table('users')->where('email', $mail)->where('id', '<>', $u->id)->exists()) {
                    $why = '舊站 email 已被別的帳號用了';
                } else {
                    $plan[] = ['email', (int) $u->id, $mail];
                }
            }
            if ($why !== null) {
                $skip[$why][] = $lid;
            }
        }

        $count = fn (string $k) => count(array_filter($plan, fn ($p) => $p[0] === $k));
        $this->info(sprintf('%s：名單 %d 行；會改密碼 %d、email %d（共 %d）', $this->option('apply') ? '寫入' : '試算（沒有寫入）', count($list), $count('password'), $count('email'), count($plan)));
        foreach ($skip as $why => $ids) {
            $this->line(sprintf('  略過・%s：%d', $why, count($ids)) . ($this->option('ids') ? '：' . implode(', ', $ids) : ''));
        }
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }

        if ((string) $this->option('expect') !== (string) count($plan)) {
            $this->error(sprintf('--expect 要等於這次「會改」的筆數 %d，沒有寫入。', count($plan)));

            return self::FAILURE;
        }
        if (! $this->backupIsFresh()) {
            $this->error('找不到夠新的備份（先跑 tools/backup-db.sh），沒有寫入。');

            return self::FAILURE;
        }
        DB::transaction(function () use ($plan) {
            foreach ($plan as [$kind, $id, $value]) {
                DB::table('users')->where('id', $id)->update($kind === 'password'
                    ? ['password' => $value, 'remember_token' => Str::random(60)]
                    : ['email' => $value]);
            }
        });
        $this->info(sprintf('已寫入 %d 筆。', count($plan)));

        return self::SUCCESS;
    }

    /** @return list<list<string>>|null */
    private function readTsv(string $path, int $cols): ?array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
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
