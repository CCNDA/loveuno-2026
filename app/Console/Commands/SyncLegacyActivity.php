<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// 舊站的「最近登入」「最近更新」搬到新版（熊叔叔 2026-12-10 TG「最近更新/最近登入 感覺時間點怪怪的」→ 甲 照這樣修；Asana 1221374392480982）
//
// - 最近登入：舊站 basic.login_date → users.last_login_at（新版只在登入公測站時寫，舊站登入的時間原本沒搬）
// - 最近更新：舊站 basic.modify_date → profiles.content_updated_at（舊站個人資料、日記、手機認證都會更新 modify_date，個人頁顯示的就是它）
// - 兩邊取比較新的：會員在新版登入／改資料的時間不會被舊站比較舊的值蓋掉
// - 時間：舊站 PHP 用台北時間寫字串、連線 session 是 UTC → 讀出來就是台北牆上時間，app.timezone 也是台北 → 原字串直接寫（同 legacy:backfill-extras）
// - 0000-00-00、未來超過一小時的壞值不搬
// - 用 query builder 寫：不觸發 model 事件，不排回寫舊站，也不會把 content_updated_at 刷成現在
// - 可以重複跑；公測同步每 15 分鐘跑一次（全表約兩萬列、三欄，只寫有變的）
class SyncLegacyActivity extends Command
{
    protected $signature = 'legacy:sync-activity {--dry-run : 只算筆數，不寫}';

    protected $description = '舊站最後登入（login_date）、最後修改（modify_date）→ 新版最近登入、最近更新（取比較新的）';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $users = [];   // 舊站編號 → [新版 id, 目前 last_login_at]
        foreach (DB::table('users')->whereNotNull('legacy_id')->whereNull('deleted_at')->get(['id', 'legacy_id', 'last_login_at']) as $u) {
            $users[(int) $u->legacy_id] = [(int) $u->id, (string) $u->last_login_at];
        }
        $profiles = DB::table('profiles')->pluck('content_updated_at', 'user_id')->map(fn ($v) => (string) $v)->all();   // 新版 id → 目前 content_updated_at
        $limit = now()->addHour()->format('Y-m-d H:i:s');
        $valid = fn (string $s): bool => preg_match('/^(199\d|20\d\d)-\d\d-\d\d \d\d:\d\d:\d\d$/', $s) === 1 && $s <= $limit;

        $login = 0;
        $updated = 0;
        DB::connection('legacy')->table('basic')->select(['id', 'login_date', 'modify_date'])->orderBy('id')
            ->chunk(5000, function ($rows) use ($users, $profiles, $valid, $dry, &$login, &$updated) {
                foreach ($rows as $r) {
                    [$uid, $current] = $users[(int) $r->id] ?? [null, ''];
                    if ($uid === null) {
                        continue;   // 新版沒有這位（或已註銷）
                    }
                    $ld = (string) $r->login_date;
                    if ($valid($ld) && $ld > $current) {
                        // 資料庫層再比一次：讀快照之後會員剛好在新版登入（或匯入同時在寫），不倒退蓋掉（小雙 12/11）
                        $login += $dry ? 1 : DB::table('users')->where('id', $uid)
                            ->where(fn ($w) => $w->whereNull('last_login_at')->orWhere('last_login_at', '<', $ld))
                            ->update(['last_login_at' => $ld]);
                    }
                    $md = (string) $r->modify_date;
                    if (array_key_exists($uid, $profiles) && $valid($md) && $md > $profiles[$uid]) {
                        $updated += $dry ? 1 : DB::table('profiles')->where('user_id', $uid)
                            ->where(fn ($w) => $w->whereNull('content_updated_at')->orWhere('content_updated_at', '<', $md))
                            ->update(['content_updated_at' => $md]);
                    }
                }
            });

        $this->info(sprintf('%s最近登入 %d 位、最近更新 %d 位', $dry ? '（試跑）要改 ' : '已改 ', $login, $updated));

        return self::SUCCESS;
    }
}
