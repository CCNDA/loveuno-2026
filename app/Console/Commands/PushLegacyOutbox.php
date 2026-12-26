<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\LegacyConflict;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

// 公測：把新版的寫入回寫到舊站（熊叔叔 11/18 選乙「含回寫全部做完」、11/20 選丙「照原訂 11/22」；Asana 1220564106252789）。
// 讀 legacy_outbox（BetaChangeRecorder 排的），照下面的對照寫進舊站 basic／profile／diary／relationship。
// - 舊站連線帳號 lu2026_legacy 只有：basic 的 nickname、modify_date 兩欄 UPDATE；profile UPDATE；diary INSERT／UPDATE；relationship INSERT／UPDATE／DELETE
// - 舊表是 utf8mb3：emoji 這類 4 位元組字元先換成「□」（11/18 欄位對照查到的坑）
// - 時間：舊站 PHP 用 Asia/Taipei 寫 basic.modify_date 字串、連線用伺服器預設時區 → 回寫也寫台北時間字串、不改連線時區
//   （原本連線設 UTC、寫 UTC，回寫的那幾筆比實際早 8 小時，舊站排序／顯示會錯；小布 11/21 審查 🟠3）
// - 編號：新版存的 users.legacy_id、diaries.legacy_id；新版自己開的帳號（沒有 legacy_id）不回寫，標 skipped
// - 新日記寫進舊站後，把舊站編號用 query builder 存回新版（不觸發 model 事件 → 不會再排一次，防迴圈）
// - 每筆自己一個嘗試：失敗記 last_error、attempts+1，5 次以後標 failed 不再自動重試；成功標 sent
// - 生日不回寫：新版只有出生年，寫回去會蓋掉舊站的月日
// - 交友條件（熊叔叔 11/24「交友條件也要寫回」）→ profile.hope_*，只在這次真的改了（payload._changed）才寫，
//   舊的 outbox 沒有 _changed 就不寫。文字欄空白 → 「不拘」（舊站表單的選項）；
//   年齡／身高／體重空白的那一端 → 舊站表單的上下限（舊站配對是 hope_age1 <= 對方年齡 <= hope_age2，上下限＝不限；
//   原本兩端都空寫 0、0，在舊站等於誰都配不到，小布 11/24 審查 c）。匯入時剛好等於上下限的那一端再變回空白（對稱，不來回打轉）
// - 照順序：同一筆（model＋record_id）前面還有沒送成功的（pending／failed），後面的這一輪先不送，
//   不然下一輪重送舊的那筆會把新內容蓋回去（小布 11/21 審查 🟠3）；failed 的要人處理後才會放行
// - 同一時間只跑一支（storage/framework/legacy-push-outbox.lock 的 flock；被另一支佔住就印一行、回 0；flock 其他失敗回 4）：
//   兩支同時跑會都查到「舊站沒有」各寫一份（小布 12/23 審查在 bruno-lab 重現）；--dry-run 不寫，不拿鎖
//   鎖檔開不了 → 印 🔴、結束碼 4（EXIT_LOCK_UNAVAILABLE），不能安靜停掉
// - 日記新增重送時先找舊站有沒有一模一樣的一篇（上次 insert 成功、存回編號之前出錯），有就沿用（🟠4）
// - 送禮（Asana 1221048056233496）：只回寫新送出的一筆 INSERT gift，要 lu2026_legacy 對 gift 表的 INSERT 權限。
//   · giftid：舊站 1–12 是「送女生」那組、13–24 是「送男生」那組（docs/legacy-migration.md；gift.php 依收禮人性別列出），
//     單雙號沒有意義；匯入是二換一 intdiv(舊+1, 2)，回寫取 2×新−1，再匯入一次會回到同一個新編號（來回不漂移）
//     不看收禮人性別（大沈 12/22 退回第 3 點）：新 1–6 來自舊「送女生」組、7–12 來自舊「送男生」組，換到另一組就是另一張圖；
//     舊站顯示禮物（member/gift.php 收到的禮物、admin/list_gift.php）只用 img/gift{giftid}.jpg、不依性別篩，所以回寫一律照「同一張圖」取號。
//     例：新版 2 號送男生 → 舊站 giftid 3（送女生組的圖），舊站照樣顯示；只是舊站自己的送禮頁不會列給男生選
//   · 積點不碰舊站：新版送禮已在新版積點帳本扣 3 點；舊站餘額每次同步會結轉成新版的「舊站積點結轉」，
//     若回寫時也在舊站扣 3 點，同步後會變成扣兩次。退回（gift_refund）同理只在新版退
//   · 看過不回寫：舊站 open=1 是「好人卡」，不是「看過」
//   · 簡訊照舊站 gift.php 的存法：< > 換成 &lt; &gt;、' 換成 ‵。message 欄雖是 utf8mb4，legacy 連線是 utf8mb3，
//     emoji 送過去會變「????」（測試抓到的），所以跟其他欄位一樣先換成「□」
//   · 舊站同一對同一天已經有一份：三項（品項、換算後簡訊、台北送出時間）全同才沿用，否則轉人工（matchLegacyGift；大沈 12/22 退回）
//   · 寫完把舊站編號存回 gifts.legacy_id（query builder，不觸發事件）；下一輪匯入看到 legacy_id 已有就略過，不會變兩份
class PushLegacyOutbox extends Command
{
    protected $signature = 'legacy:push-outbox {--limit=200 : 這次最多處理幾筆} {--dry-run : 只列出要做什麼，不寫舊站、不改狀態}';

    protected $description = '公測回寫：把 legacy_outbox 待送的寫進舊站（只印編號與筆數）';

    private const MAX_ATTEMPTS = 5;

    // 鎖檔開不了（例：有人 sudo 手動跑過、鎖檔變 root 擁有）專用的結束碼：beta-sync.sh 看到就 🔴、exit 1（小布 12/23 複審）
    public const EXIT_LOCK_UNAVAILABLE = 4;

    /**
     * 測試用替身：fn($fh, &$wouldBlock): bool。null＝用真的 flock（正式一律 null）。
     *
     * @var (\Closure(resource, int&): bool)|null
     */
    public static ?\Closure $flockUsing = null;

    public const LEGACY_TEXT_MAX = 65535; // 舊站 TEXT 欄位的位元組上限
    public const BOXED_NOTE = '（emoji 編碼後放不下舊站 TEXT，這篇 emoji 退回 □）';

    public static function fit(?string $s): string
    {
        return preg_replace('/[\x{10000}-\x{10FFFF}]/u', '□', (string) $s);
    }

    /**
     * 日記內文專用：4 位元組字元（手機 emoji 😀 等）改存成舊站 h2019/emoji_lib.php 的編碼——
     * 一對 UTF-16 代理字元、各寫成 \uXXXX（小寫十六進位，跟 emoji_encode 用 json_encode 產生的一樣；
     * emoji_encode_bind 存進資料庫是單一反斜線）。舊站顯示 diary.content 時會 emoji_decode 還原，
     * 反向匯出 tools/legacy_export_content.php 也用 emoji_decode，來回不會變亂碼或重複編碼。
     * 只轉 4 位元組字元：3 位元組（❤ U+2764、ZWJ U+200D、變體選擇符 U+FE0F 等）utf8mb3 存得下，原樣寫，
     * 不像 emoji_encode 連 U+2000～U+FFFF 都轉（那樣位元組變 2 倍，且解碼結果一樣）。
     * 標題、暱稱、個人資料舊站顯示時不解碼，照舊用 fit() 換成 □（Asana 1221797130725211）。
     */
    public static function legacyEmoji(?string $s): string
    {
        return preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', static function (array $m): string {
            $v = mb_ord($m[0], 'UTF-8') - 0x10000;

            return sprintf('\\u%04x\\u%04x', 0xD800 | ($v >> 10), 0xDC00 | ($v & 0x3FF));
        }, (string) $s);
    }

    // 舊站 diary.content：emoji 照舊站編碼（每個 12 位元組）；編碼後放不下 TEXT 就退回 □（3 位元組），還放不下才由下面的長度檢查擋。
    // 順序一定是 e() → 反斜線換成 &#92; → emoji 編碼 → 換行換成 <br>（legacyBr，舊站存法）：舊站 emoji_decode 會把內文裡所有 \uXXXX 解回字、
    // 再刪「緊接非 ASCII 字前的反斜線」，會員自己打的 \u4e2d、C:\資料、\😀 會被改掉；舊站 main 沒有 79e391b 熱修時，
    // 字面 \u003c 還會解成真的 <。先把會員的反斜線變成 &#92;（舊站直接輸出／textarea 顯示成 \，新站 legacy_text 的
    // html_entity_decode 還原），之後只剩 emoji 編碼自己的反斜線（小布 12/24 審 71d0ada 需修）。
    // $boxed：有退回 □ 時設 true，呼叫端記進 outbox 備註，不讓「emoji 變 □」看不見。
    public static function legacyContent(?string $body, ?bool &$boxed = null): string
    {
        $safe = str_replace('\\', '&#92;', e((string) $body));
        $enc = self::legacyBr(self::legacyEmoji($safe));
        $boxed = strlen($enc) > self::LEGACY_TEXT_MAX;

        return $boxed ? self::legacyBr(self::fit($safe)) : $enc;
    }

    // 舊站存法（member/write_diary.php 56 行、profile1.php 147 行）：CRLF 整個換成 <br>、不留換行。
    // nl2br 會留著原本的換行（<br>\n），反向匯出把 <br> 再變成換行 → 來回一趟換行加倍。
    public static function legacyHtml(?string $s): string
    {
        return self::legacyBr(e(self::fit($s)));
    }

    // 換行整個換成 <br>、不留換行（舊站 write_diary.php／edit_diary.php／profile1.php 的存法）；CRLF 排在前面，一個換行只變一個 <br>
    private static function legacyBr(string $s): string
    {
        return str_replace(["\r\n", "\r", "\n"], '<br>', $s);
    }

    // 舊站表單的範圍（member/profile2.php：年齡 18～99、身高 90～220、體重 30～200）；ImportLegacyExport 也用
    public const HOPE_RANGE = ['age' => [18, 99], 'height' => [90, 220], 'weight' => [30, 200]];

    // 新版交友條件 → 舊站 profile.hope_*；只回傳這次有改的那幾組
    public static function hopeFields(array $p): array
    {
        $changed = $p['_changed'] ?? null;
        if (! is_array($changed)) {
            return [];
        }
        $set = [];
        foreach (['pref_gender' => 'hope_sex', 'pref_marital' => 'hope_marriage', 'pref_faith' => 'hope_religion', 'pref_place' => 'hope_live_place'] as $new => $old) {
            if (in_array($new, $changed, true)) {
                $v = trim((string) ($p[$new] ?? ''));
                $set[$old] = $v === '' ? '不拘' : mb_substr(self::legacyText(mb_substr($v, 0, 20)), 0, 20);
            }
        }
        foreach (self::HOPE_RANGE as $k => [$lo, $hi]) {
            if (! array_intersect(["pref_{$k}_min", "pref_{$k}_max"], $changed)) {
                continue;
            }
            $a = is_numeric($p["pref_{$k}_min"] ?? null) ? (int) $p["pref_{$k}_min"] : null;
            $b = is_numeric($p["pref_{$k}_max"] ?? null) ? (int) $p["pref_{$k}_max"] : null;
            [$set["hope_{$k}1"], $set["hope_{$k}2"]] = [$a ?? $lo, $b ?? $hi];
        }

        return $set;
    }

    // 新版 12 種 → 舊站編號：二換一的反向取單號（舊 1、2 → 新 1，回寫用 1；舊 23、24 → 新 12，回寫用 23）
    public static function legacyGiftId(int $item): int
    {
        return max(1, min(12, $item)) * 2 - 1;
    }

    // 舊站存檔前做的三個替換（member/write_diary.php、edit_diary.php 的 subject，profile1.php，gift.php 的簡訊）：
    // < → &lt;、> → &gt;、' → ‵。舊站顯示標題、暱稱、居住地／教會／職業時直接 echo、不再跳脫，
    // 回寫不換就是舊站前後台的儲存型 XSS（Asana 1221843019891172）。emoji 照舊用 fit() 換成 □（舊站這幾欄不解碼）。
    // 只換這三個、& 不動，跟舊站一樣；匯出端（tools/legacy_export_content.php）會還原。
    public static function legacyText(?string $s): string
    {
        return str_replace(['<', '>', "'"], ['&lt;', '&gt;', '‵'], self::fit($s));
    }

    // 舊站 gift.php 存簡訊前做的三個替換＝legacyText
    public static function legacyGiftMessage(?string $s): string
    {
        return self::legacyText($s);
    }

    // 指令層的鎖（小布 12/23 審查：兩支同時跑會都查到「舊站沒有」、各寫一份）。
    // 用 storage 底下一個檔 flock：同一台主機跨程序有效、程序死掉系統會自動放掉，不靠 cache driver 的設定
    // （beta-sync.sh 的 flock 只擋排程彼此重疊，擋不到有人手動下指令）
    public static function lockPath(): string
    {
        return storage_path('framework/legacy-push-outbox.lock');
    }

    public function handle(): int
    {
        if ($this->option('dry-run')) {
            return $this->pushAll();
        }
        $fh = @fopen(self::lockPath(), 'c');
        if ($fh === false) {
            $this->error('🔴 回寫：開不了鎖檔 ' . self::lockPath() . '（是不是用 sudo 跑過、變成 root 擁有？）這次一筆都沒送');

            return self::EXIT_LOCK_UNAVAILABLE;
        }
        // flock 回 false 有兩種：真的被另一支佔住（第三參數 would_block=1）→ 跳過、回 0；
        // 其他（檔案系統不支援、NFS、I/O 錯誤…）→ 不能當成「另一支在跑」安靜跳過，印 🔴、回 4，beta-sync 才會報（大沈 12/24 審查）
        $wouldBlock = 0;
        $got = self::$flockUsing !== null
            ? (self::$flockUsing)($fh, $wouldBlock)
            : flock($fh, LOCK_EX | LOCK_NB, $wouldBlock);
        if (! $got) {
            fclose($fh);
            if ($wouldBlock) {
                $this->info('回寫：另一支 legacy:push-outbox 正在跑，這次跳過');

                return self::SUCCESS;
            }
            $this->error('🔴 回寫：鎖檔 ' . self::lockPath() . ' 上鎖失敗（不是被另一支佔住），這次一筆都沒送');

            return self::EXIT_LOCK_UNAVAILABLE;
        }
        try {
            return $this->pushAll();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function pushAll(): int
    {
        $legacy = DB::connection('legacy');
        $rows = DB::table('legacy_outbox')->where('status', 'pending')->orderBy('id')->limit((int) $this->option('limit'))->get();
        $n = ['sent' => 0, 'skipped' => 0, 'error' => 0, 'held' => 0, 'manual' => 0];
        foreach ($rows as $r) {
            $earlier = DB::table('legacy_outbox')->where('model', $r->model)->where('record_id', $r->record_id)
                ->where('id', '<', $r->id)->whereIn('status', ['pending', 'failed'])->exists();
            if ($earlier && ! $this->option('dry-run')) {
                $n['held']++;
                continue;
            }
            try {
                $what = $this->apply($r, $legacy, (bool) $this->option('dry-run'));
                if ($this->option('dry-run')) {
                    $this->line("#{$r->id} {$r->model} {$r->action} {$r->record_id} → {$what}");
                    continue;
                }
                $status = str_starts_with($what, 'skip') ? 'skipped' : 'sent';
                DB::table('legacy_outbox')->where('id', $r->id)->update(['status' => $status, 'last_error' => $status === 'skipped' || str_contains($what, self::BOXED_NOTE) ? $what : null, 'sent_at' => now(), 'updated_at' => now()]);
                if (str_contains($what, self::BOXED_NOTE)) {
                    $this->warn("#{$r->id} {$what}");
                }
                $n[$status === 'sent' ? 'sent' : 'skipped']++;
            } catch (LegacyConflict $e) {
                // 轉人工：直接標 failed、不自動重試；同一筆後面排的也會被擋住，等人處理
                DB::table('legacy_outbox')->where('id', $r->id)->update([
                    'attempts' => $r->attempts + 1,
                    'status' => 'failed',
                    'last_error' => mb_substr('轉人工：' . $e->getMessage(), 0, 500),
                    'updated_at' => now(),
                ]);
                $n['manual']++;
            } catch (Throwable $e) {
                $attempts = $r->attempts + 1;
                DB::table('legacy_outbox')->where('id', $r->id)->update([
                    'attempts' => $attempts,
                    'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                    'updated_at' => now(),
                ]);
                $n['error']++;
            }
        }
        $this->info(sprintf('回寫：送出 %d、略過 %d、出錯 %d、轉人工 %d、等前一筆 %d（共 %d 筆待送）', $n['sent'], $n['skipped'], $n['error'], $n['manual'], $n['held'], $rows->count()));

        return $n['error'] + $n['manual'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function legacyIdOf(int $userId): ?int
    {
        $id = DB::table('users')->where('id', $userId)->value('legacy_id');

        return $id === null ? null : (int) $id;
    }

    // 送禮寫進舊站前，看舊站同一對、同一天已經有沒有（大沈 12/22 退回：原本重送時只比雙方＋日期＋品項，
    // 舊站已有簡訊甲、新版這份是簡訊乙時會綁到甲並報「新增」，乙沒寫進去）
    // - 沒有 → 回 null，照常新增
    // - 正好一筆、沒被別的新版禮物綁走、品項／簡訊（換算後）／送出時間（台北、到秒）三項都一樣
    //   → 就是上次寫進去、存回編號前出錯的那一筆，沿用
    // - 其他（任一項不同、超過一筆、已經是別的新版禮物）→ 丟 LegacyConflict 轉人工：
    //   舊站一對一天只能一份（gift.php 送出前查 sendee＋sender＋send_date），自動新增會變成舊站同一天兩份、
    //   下一輪匯入其中一份還會被新版唯一索引擋掉；自動沿用會吃掉新版這份的內容。兩邊都不能猜
    //   last_error 只寫編號和哪一項不同，不寫簡訊內容
    public function matchLegacyGift($legacy, array $row, int $giftId): ?int
    {
        $same = $legacy->table('gift')->where('sender', $row['sender'])->where('sendee', $row['sendee'])
            ->where('send_date', $row['send_date'])->orderBy('id')->get(['id', 'giftid', 'send_timestamp', 'message']);
        if ($same->isEmpty()) {
            return null;
        }
        $ids = $same->pluck('id')->map(fn ($v) => (int) $v)->all();
        $bound = DB::table('gifts')->whereIn('legacy_id', $ids)->where('id', '<>', $giftId)->pluck('id', 'legacy_id')->all(); // 自己不算（小布 12/23）
        if (count($same) > 1) {
            throw new LegacyConflict('舊站同一天已有 ' . count($same) . ' 份（gift#' . implode('、#', $ids) . '）');
        }
        $o = $same[0];
        if ($bound !== []) {
            throw new LegacyConflict("舊站 gift#{$o->id} 已經是新版禮物#" . reset($bound) . '，同一天不能再送一份');
        }
        $diff = [];
        if ((int) $o->giftid !== $row['giftid']) {
            $diff[] = "品項（舊站 {$o->giftid}、新版換算 {$row['giftid']}）";
        }
        if ((string) $o->message !== $row['message']) {
            $diff[] = '簡訊';
        }
        if ((string) $o->send_timestamp !== $row['send_timestamp']) {
            $diff[] = "送出時間（舊站 {$o->send_timestamp}、新版換算 {$row['send_timestamp']}）";
        }
        if ($diff !== []) {
            throw new LegacyConflict("舊站同一天已有 gift#{$o->id}，" . implode('、', $diff) . ' 不同');
        }

        return (int) $o->id;
    }

    private function apply(object $r, $legacy, bool $dry): string
    {
        $p = json_decode((string) $r->payload, true) ?: [];
        switch ($r->model) {
            case 'User':
                $lid = $this->legacyIdOf((int) $r->record_id);
                if ($lid === null) {
                    return 'skip：新版自己開的帳號，舊站沒有';
                }
                if ($r->action !== 'updated' || ! array_key_exists('name', $p)) {
                    return 'skip：只回寫改暱稱';
                }
                $dry || $legacy->table('basic')->where('id', $lid)->update(['nickname' => self::legacyText($p['name']), 'modify_date' => now('Asia/Taipei')->format('Y-m-d H:i:s')]);

                return "basic#{$lid} nickname";

            case 'Profile':
                $lid = $this->legacyIdOf((int) ($p['user_id'] ?? 0));
                if ($lid === null) {
                    return 'skip：新版自己開的帳號，舊站沒有';
                }
                if ($r->action === 'deleted') {
                    return 'skip：個人資料刪除不回寫';
                }
                $set = [];
                if (array_key_exists('gender', $p) && in_array($p['gender'], ['男', '女'], true)) $set['sex'] = $p['gender'];
                foreach (['live_place' => 'live_place', 'church' => 'church', 'job' => 'job'] as $new => $old) {
                    if (array_key_exists($new, $p)) $set[$old] = self::legacyText($p[$new]);
                }
                if (array_key_exists('church_visible', $p)) $set['church_show'] = $p['church_visible'] ? 1 : 0;
                if (array_key_exists('intro', $p)) $set['intro'] = self::legacyHtml($p['intro']); // 舊站存 <br>
                $set += self::hopeFields($p);
                if ($set === []) {
                    return 'skip：沒有要回寫的欄位';
                }
                $dry || $legacy->table('profile')->where('id', $lid)->update($set);

                return "profile#{$lid} " . implode(',', array_keys($set));

            case 'Diary':
                $owner = $this->legacyIdOf((int) ($p['user_id'] ?? DB::table('diaries')->where('id', $r->record_id)->value('user_id') ?? 0));
                if ($owner === null) {
                    return 'skip：作者是新版自己開的帳號';
                }
                $old = DB::table('diaries')->where('id', $r->record_id)->first(['legacy_source', 'legacy_id']);
                $src = $old->legacy_source ?? ($p['legacy_source'] ?? null);
                if ($src !== null && $src !== 'diary') {
                    return "skip：舊站來源是 {$src}（不是 diary 表），不回寫";
                }
                if ($r->action !== 'deleted' && $old === null) {
                    return 'skip：這篇已經在新版刪掉了';   // 新增還沒送就被刪：不要在舊站留一篇刪不掉的
                }
                $lid = ($old && $old->legacy_source === 'diary') ? (int) $old->legacy_id : (($p['legacy_source'] ?? null) === 'diary' ? (int) $p['legacy_id'] : null);
                // 管理員隱藏的日記舊站也不公開，恢復後回公開（小布 12/23 PR #37 審查 1）
                $status = ($p['visibility'] ?? 'public') === 'public' && empty($p['hidden_at']) ? 0 : -1;
                if ($r->action === 'deleted') {
                    if ($lid === null) {
                        return 'skip：舊站本來就沒有這篇';
                    }
                    $dry || $legacy->table('diary')->where('id', $lid)->update(['status' => -1]);

                    return "diary#{$lid} 隱藏";
                }
                $row = ['ownerid' => $owner, 'subject' => self::legacyText($p['title'] ?? ''), 'content' => self::legacyContent($p['body'] ?? '', $boxed),
                    'date' => substr((string) ($p['published_on'] ?? now('Asia/Taipei')->toDateString()), 0, 10), 'status' => $status];
                // 舊站 diary.subject／content 是 TEXT（cora-lab 舊站開發庫 12/23 查過），舊站連線 strict=false → 超過 65535 位元組會被安靜截斷、這邊還標 sent。
                // e() 讓引號變 6 倍、換行變 <br>（4 倍），新版本文 10000 字（表情算 1 字）最壞會超過：組好後超長就不寫、當錯誤，
                // 照既有流程記 last_error、重試 5 次後 failed 交人工（小布 12/23 複審 65a430f 第 1 項）
                foreach (['subject', 'content'] as $col) {
                    if (strlen($row[$col]) > self::LEGACY_TEXT_MAX) {
                        throw new \RuntimeException("舊站 diary.{$col} 放不下：" . strlen($row[$col]) . ' 位元組，上限 ' . self::LEGACY_TEXT_MAX . '（不寫，免得被截斷；請人工處理）');
                    }
                }
                if ($lid !== null) {
                    $dry || $legacy->table('diary')->where('id', $lid)->update($row);

                    return "diary#{$lid} 更新" . ($boxed ? self::BOXED_NOTE : '');
                }
                if ($dry) {
                    return 'diary 新增';
                }
                $dup = $r->attempts > 0
                    ? $legacy->table('diary')->where('ownerid', $owner)->where('subject', $row['subject'])->where('date', $row['date'])->where('content', $row['content'])->orderByDesc('id')->value('id')
                    : null;
                $newId = $dup !== null ? (int) $dup : (int) $legacy->table('diary')->insertGetId($row + ['pic' => '', 'is_r2' => 0]);
                DB::table('diaries')->where('id', $r->record_id)->update(['legacy_source' => 'diary', 'legacy_id' => $newId]); // query builder：不觸發事件
                // 同一篇後面排著的「更新」要用這個編號
                return "diary#{$newId} 新增" . ($boxed ? self::BOXED_NOTE : '');

            case 'Gift':
                if ($r->action !== 'created') {
                    return 'skip：送禮只回寫新送出';
                }
                $g = DB::table('gifts')->where('id', $r->record_id)->first();
                if ($g === null) {
                    return 'skip：這份禮物已經在新版刪掉了';
                }
                if ($g->legacy_id !== null) {
                    return "skip：舊站已經有了（gift#{$g->legacy_id}）";
                }
                $from = $this->legacyIdOf((int) $g->sender_id);
                $to = $this->legacyIdOf((int) $g->recipient_id);
                if ($from === null || $to === null) {
                    return 'skip：有一方是新版自己開的帳號';
                }
                $row = [
                    'giftid' => self::legacyGiftId((int) $g->item),
                    'sender' => $from,
                    'sendee' => $to,
                    'send_timestamp' => \Illuminate\Support\Carbon::parse($g->created_at, config('app.timezone'))->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s'),
                    'send_date' => substr((string) $g->sent_on, 0, 10),
                    'message' => self::legacyGiftMessage($g->message),
                ];
                if ($dry) {
                    return "gift 新增（{$from}→{$to} 舊編號 {$row['giftid']}）";
                }
                // 每次都先核對（不只 attempts>0）：程序在 insert 之後、存回編號之前被砍掉時 attempts 還是 0
                $newId = $this->matchLegacyGift($legacy, $row, (int) $g->id) ?? (int) $legacy->table('gift')->insertGetId($row);
                DB::table('gifts')->where('id', $g->id)->update(['legacy_id' => $newId]); // query builder：不觸發事件

                return "gift#{$newId} 新增";

            case 'Friendship':
                $a = $this->legacyIdOf((int) ($p['user_id'] ?? 0));
                $b = $this->legacyIdOf((int) ($p['friend_id'] ?? 0));
                if ($a === null || $b === null) {
                    return 'skip：有一方是新版自己開的帳號';
                }
                $pair = fn ($q) => $q->where(fn ($w) => $w->where('sender', $a)->where('sendee', $b))->orWhere(fn ($w) => $w->where('sender', $b)->where('sendee', $a));
                if ($r->action === 'deleted') {
                    $dry || $legacy->table('relationship')->where($pair)->delete();

                    return "relationship {$a}-{$b} 刪除";
                }
                $level = (int) ($p['level'] ?? 1);
                if ($legacy->table('relationship')->where($pair)->exists()) {
                    $dry || $legacy->table('relationship')->where($pair)->update(['relationship' => $level]);

                    return "relationship {$a}-{$b} 等級 {$level}";
                }
                $dry || $legacy->table('relationship')->insert(['sender' => $a, 'sendee' => $b, 'relationship' => $level]);

                return "relationship {$a}-{$b} 新增";
        }

        return 'skip：不認得的 model';
    }
}
