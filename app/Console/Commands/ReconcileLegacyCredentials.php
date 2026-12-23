<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// 正式切換前對帳：公測期間在舊站改過密碼、email 的會員（Asana 1221265817500786；小布 12/23 審切換手冊 §五-5）。
// 起因：legacy:import-export --update-from-legacy 增量不動 email、密碼（ImportLegacyExport.php 241 行），
// 已搬過的會員之後在舊站改的密碼、email 都不會到新版，1/1 用現在的密碼登不進去。
//
// 這支只讀、只數：不寫新版、不寫舊站。只印筆數（--ids 才印舊站編號），不印 email、密碼。
// - 密碼：舊站 basic.password 是明文 → Hash::check(舊站明文, 新版雜湊)。對不上有兩種：
//   新版改過（重設密碼、會員中心改密碼）或舊站改過。新版改密碼 audit 不留內容（BetaChangeRecorder SECRET），
//   但會留一筆 users 表、after 只有 updated_at 的紀錄（本人或 guest＝忘記密碼重設）→ 有這筆就算「新版可能改過」，沒有就算「舊站改過」。
//   bcrypt 一位約 0.2 秒：先用 --limit=200 量時間。
// - email：大小寫、前後空白不算不同。對不上時，beta_audits 有本人（actor user:…）改 email 的紀錄 → 新版改過；
//   沒有 → 舊站改過；舊站的新 email 已經被新版別的帳號用了，另外數（不能直接照舊站蓋）。
// - 在新版註銷的（deleted_at）不算；舊站已經沒有這個編號的另外數。
class ReconcileLegacyCredentials extends Command
{
    protected $signature = 'legacy:reconcile-credentials {--limit=0 : 只看前幾位（量時間用；0＝全部）} {--ids : 各類印出舊站編號（不印 email、密碼）}';

    protected $description = '切換前對帳（只讀）：數出公測期間在舊站改過密碼、email、新版沒跟上的會員';

    public function handle(): int
    {
        $started = microtime(true);
        $limit = max(0, (int) $this->option('limit'));
        $q = DB::table('users')->whereNotNull('legacy_id')->whereNull('deleted_at')->orderBy('id')->select('id', 'legacy_id', 'email', 'password');
        if ($limit > 0) {
            $q->limit($limit);
        }
        $users = $q->get();

        $buckets = array_fill_keys([
            'legacy_missing', 'pw_same', 'pw_legacy_empty', 'pw_new_changed', 'pw_legacy_changed',
            'mail_same', 'mail_new_changed', 'mail_legacy_changed', 'mail_legacy_taken',
        ], []);

        foreach ($users->chunk(500) as $chunk) {
            $legacy = DB::connection('legacy')->table('basic')->whereIn('id', $chunk->pluck('legacy_id')->all())
                ->select('id', 'email', 'password')->get()->keyBy('id');
            $ids = $chunk->pluck('id')->map(fn ($v) => (string) $v)->all();
            // 新版這些會員在 beta_audits 留的 users 表紀錄（本人或 guest）：改過哪些欄位
            $audits = DB::table('beta_audits')->where('table_name', 'users')->whereIn('record_id', $ids)
                ->where(fn ($w) => $w->where('actor', 'like', 'user:%')->orWhere('actor', 'guest'))
                ->get(['record_id', 'actor', 'after'])->groupBy('record_id');

            foreach ($chunk as $u) {
                $lid = (int) $u->legacy_id;
                $old = $legacy->get($lid);
                if ($old === null) {
                    $buckets['legacy_missing'][] = $lid;

                    continue;
                }
                $rows = $audits->get((string) $u->id, collect());
                $keys = fn ($r) => array_keys(json_decode((string) $r->after, true) ?: []);

                $plain = (string) $old->password;
                if ($plain === '') {
                    $buckets['pw_legacy_empty'][] = $lid;
                } elseif (Hash::check($plain, (string) $u->password)) {
                    $buckets['pw_same'][] = $lid;
                } else {
                    $newChanged = $rows->contains(fn ($r) => $keys($r) === ['updated_at']);
                    $buckets[$newChanged ? 'pw_new_changed' : 'pw_legacy_changed'][] = $lid;
                }
                unset($plain);

                $oldMail = mb_strtolower(trim((string) $old->email));
                if ($oldMail === mb_strtolower(trim((string) $u->email))) {
                    $buckets['mail_same'][] = $lid;
                } elseif ($rows->contains(fn ($r) => str_starts_with((string) $r->actor, 'user:') && in_array('email', $keys($r), true))) {
                    $buckets['mail_new_changed'][] = $lid;
                } elseif ($oldMail !== '' && DB::table('users')->where('email', $oldMail)->where('id', '<>', $u->id)->exists()) {
                    $buckets['mail_legacy_taken'][] = $lid;
                } else {
                    $buckets['mail_legacy_changed'][] = $lid;
                }
            }
        }

        $labels = [
            'legacy_missing' => '舊站已經沒有這個編號',
            'pw_same' => '密碼：兩邊一樣',
            'pw_legacy_empty' => '密碼：舊站是空的（不比）',
            'pw_new_changed' => '密碼：對不上、新版可能改過（有只改 updated_at 的紀錄）',
            'pw_legacy_changed' => '🔴 密碼：對不上、新版沒改過＝舊站改過（要處理）',
            'mail_same' => 'email：兩邊一樣',
            'mail_new_changed' => 'email：新版本人改過',
            'mail_legacy_changed' => '🔴 email：舊站改過、新版沒跟上（要處理）',
            'mail_legacy_taken' => '🔴 email：舊站改過，但新的 email 已經是新版別的帳號（不能直接蓋）',
        ];
        $this->info(sprintf('對帳（只讀）：新版舊站會員 %d 位%s', $users->count(), $limit > 0 ? "（--limit={$limit}）" : ''));
        foreach ($labels as $k => $label) {
            $n = count($buckets[$k]);
            $this->line(sprintf('  %s：%d', $label, $n));
            if ($this->option('ids') && $n > 0) {
                $this->line('    ' . implode(', ', $buckets[$k]));
            }
        }
        $this->line(sprintf('費時 %.1f 秒', microtime(true) - $started));

        return self::SUCCESS;
    }
}
