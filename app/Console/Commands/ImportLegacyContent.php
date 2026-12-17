<?php

namespace App\Console\Commands;

use App\Support\AvatarImage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// 匯入 tools/legacy_export_content.php 的輸出（第二階段：日記、日記回覆、代禱、代禱回覆、好友、留言板、相簿、約會、愛的見證、阿們、禮物）。
// 對照表在 docs/legacy-migration.md；熊叔叔 10/30「3都搬」。Asana 1215470856990770。
// - 會員要先用 legacy:import-export 搬進來（用 users.legacy_id 對）；作者沒搬進來的那筆略過、印筆數
// - 舊站 status -1（後台隱藏）→ 只有作者自己看得到（private，🟠 暫定，等熊叔叔確認）；回覆的 -1 不搬；回覆不截斷（欄位是 text）
// - 舊站「彼此代禱」→ 標成代禱的日記（新版代禱是日記的一種）
// - 用 legacy_source＋legacy_id 對，重跑不會重複、也不會蓋掉會員在新版改過的內容
// - 日記照片重新轉成 JPEG（最長邊 1200，拿掉 EXIF），不用審核（跟新版一樣）
// - 好友：等級一樣（1 普通、2 聊天、3 真實），一對一列；新版已經有這一對就不動（會員在新版解除或升降過，以新版為準）
// - 留言板 → 紙條（10/29「留言板＝傳紙條」）：留言一張（留言者 → 頁主），有回覆再一張（頁主 → 留言者）；都標已讀
// - 相簿：舊站大頭照以外的照片，一人最多 9 張（新版上限），不用審核（10/29「1不用」）
// - 約會：舊站 result 0 等回覆、1／2 準備參加（日期過了新版自己算成「等確認」）、-1 婉拒、3 已參加；
//   -2 有兩種：「超過約會時間未收到答覆」（data/check_if_expire.php 寫的）→ 等回覆（日期過了新版自己算成「超過約會時間」），其他 → 取消
// - 約會留言板（12/9）：private_date_guestbook → meetup_messages，用 dateid 對到已經搬過的約會
// - 愛的見證：1 公開、0 待審核、-1 不公開
// - 阿們（熊叔叔 11/24「阿門和禮物也要搬」、甲「心情日記也加回阿們，全部搬」）：日記、彼此代禱上的 → diary_prayers；
//   舊站同一人同一篇按兩次只算一次；會員在新版取消過的不再加回來
// - 禮物（11/24「二換一，以此排序下去」）：舊站 24 種 → 新版 12 種，舊 1、2 → 新 1 … 舊 23、24 → 新 12；
//   打開過的標已讀；舊站送的刪除時不退點（點數是在舊站扣的）
class ImportLegacyContent extends Command
{
    protected $signature = 'legacy:import-content {dir : legacy_export_content.php 的輸出目錄} {--dry-run : 只算筆數} {--update-from-legacy : 公測增量：已經搬過的日記／代禱用舊站新值更新、舊站刪掉的也刪（新版改過的不動）}';

    protected $description = '匯入舊站的日記、回覆、代禱、好友、留言板（變紙條）、相簿、約會、約會留言、愛的見證、阿們、禮物';

    private array $users = [];

    private array $stats = [];

    private array $manifest = [];

    // 一次最多刪幾篇：超過就不刪、只警告（匯出不完整時不要把新版的日記大量刪掉）
    private const MAX_DELETE = 50;

    public function handle(): int
    {
        // 從舊站匯入：標成 sync → 照樣記 audit、不排回寫（防兩邊來回打轉；11/21 發現原本沒標。Asana 1220564106252789）
        \App\Support\BetaChangeRecorder::$importing = true;
        try {
            return $this->runImport();
        } finally {
            \App\Support\BetaChangeRecorder::$importing = false;
        }
    }

    private function runImport(): int
    {
        $dir = rtrim($this->argument('dir'), '/');
        if (! is_file("{$dir}/content_manifest.json")) {
            $this->error('讀不到 content_manifest.json，不像 legacy_export_content.php 的輸出目錄。');

            return self::FAILURE;
        }
        if ($this->option('update-from-legacy') && ! config('loveuno.beta_audit')) {
            // 分辨「會員在新版改過」靠 beta_audits；沒開就會把新版的修改蓋掉
            $this->error('--update-from-legacy 要在 BETA_AUDIT=true 的站才能用（靠寫入紀錄分辨新版改過的）。');

            return self::FAILURE;
        }
        // 在新版註銷的帳號不算在內：legacy_id 還留著，不排除的話，下一輪同步會把這個人的日記、相簿、好友又從舊站搬回來
        // （2026-12-03 小芯；tests/Feature/DeletedAccountSyncTest.php。舊站那邊的帳號要另外在舊站後台刪）
        $this->users = DB::table('users')->whereNotNull('legacy_id')->whereNull('deleted_at')->pluck('id', 'legacy_id')->all();
        $this->manifest = json_decode((string) file_get_contents("{$dir}/content_manifest.json"), true) ?: [];

        // 先日記、代禱，再回覆（回覆要對到上面那一層）
        // 每一種包一個交易：一筆一筆 insert 快很多；中途失敗那一種整個退回，重跑會補（已經有的會跳過）
        foreach ([
            fn () => $this->posts($dir, 'diary', false), fn () => $this->posts($dir, 'pray', true),
            fn () => $this->replies($dir, 'diary_reply', 'diary'), fn () => $this->replies($dir, 'pray_reply', 'pray'),
            fn () => $this->friends($dir), fn () => $this->guestbook($dir), fn () => $this->album($dir),
            fn () => $this->dates($dir), fn () => $this->dateMessages($dir), fn () => $this->testimonies($dir),
            fn () => $this->amens($dir), fn () => $this->gifts($dir),
        ] as $step) {
            DB::transaction($step);
        }

        foreach ($this->stats as $kind => $s) {
            $this->info(sprintf('%s：%s %d、已經有 %d、略過 %d（%s）%s', $kind, $this->option('dry-run') ? '可以匯入' : '匯入',
                $s['new'], $s['exists'], array_sum($s['skip']), $this->skipText($s['skip']),
                (isset($s['updated']) ? "、用舊站更新 {$s['updated']}" : '') . (isset($s['deleted']) ? "、舊站已刪跟著刪 {$s['deleted']}" : '')));
        }

        return self::SUCCESS;
    }

    private function posts(string $dir, string $kind, bool $prayer): void
    {
        $this->start($kind);
        $have = $this->have('diaries', $kind);
        $seen = [];
        $deletedHere = $this->deletedInNewSite('diaries', fn (array $b) => ($b['legacy_source'] ?? null) === $kind && isset($b['legacy_id']) ? (string) $b['legacy_id'] : null);
        foreach ($this->rows("{$dir}/{$kind}.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats[$kind]['exists']++;
                $seen[$id] = true;
                if ($this->option('update-from-legacy') && ! $this->option('dry-run')) {
                    $this->refreshPost($kind, $id, $r);
                }

                continue;
            }
            if (isset($deletedHere[(string) $id])) {
                $this->skip($kind, '會員在新版刪掉了');

                continue;
            }
            $user = $this->users[(int) $r['owner']] ?? null;
            if (! $user) {
                $this->skip($kind, '作者沒搬進來');

                continue;
            }
            $title = trim((string) ($r['title'] ?? ''));
            $body = trim((string) ($r['body'] ?? ''));
            if ($title === '' && $body === '') {
                $this->skip($kind, '沒有內容');

                continue;
            }
            $at = $this->time($r['date'] ?? $r['at'] ?? null) ?? now();
            if ($this->option('dry-run')) {
                $this->stats[$kind]['new']++;

                continue;
            }
            $image = $this->image($dir, (string) ($r['image'] ?? ''));
            $this->insertOrDropFile('diaries', [
                'legacy_source' => $kind, 'legacy_id' => $id, 'user_id' => $user,
                'title' => mb_substr($title !== '' ? $title : mb_substr($body, 0, 30), 0, 150),
                'body' => $body !== '' ? $body : $title,
                'visibility' => (int) ($r['status'] ?? 0) < 0 ? 'private' : 'public',
                'is_prayer' => $prayer,
                'image_path' => $image, 'image_status' => $image ? 'approved' : '', 'image_updated_at' => $image ? now() : null,
                'published_on' => $at->toDateString(), 'created_at' => $at, 'updated_at' => $at,
            ], $image);
            $seen[$id] = true; // 這次新增的也算「舊站還有」，不然下面會當成舊站已刪、當場刪掉（小布 11/21 審查 🔴1）
            $this->stats[$kind]['new']++;
        }
        if ($kind === 'diary' && $this->option('update-from-legacy') && ! $this->option('dry-run')) {
            $this->deleteGoneDiaries($seen);
        }
    }

    // 已經搬過的日記／代禱：舊站改了 → 跟著改。會員在新版改過（beta_audits 有 user: 紀錄）就以新版為準
    private function refreshPost(string $kind, int $legacyId, array $r): void
    {
        $row = DB::table('diaries')->where('legacy_source', $kind)->where('legacy_id', $legacyId)->first(['id', 'title', 'body', 'visibility']);
        if (! $row || $this->changedInNewSite((int) $row->id)) {
            return;
        }
        $title = trim((string) ($r['title'] ?? ''));
        $body = trim((string) ($r['body'] ?? ''));
        if ($title === '' && $body === '') {
            return;
        }
        $want = [
            'title' => mb_substr($title !== '' ? $title : mb_substr($body, 0, 30), 0, 150),
            'body' => $body !== '' ? $body : $title,
            'visibility' => (int) ($r['status'] ?? 0) < 0 ? 'private' : 'public',
        ];
        if ($want !== ['title' => $row->title, 'body' => $row->body, 'visibility' => $row->visibility]) {
            DB::table('diaries')->where('id', $row->id)->update($want + ['updated_at' => now()]);
            $this->stats[$kind]['updated'] = ($this->stats[$kind]['updated'] ?? 0) + 1;
        }
    }

    // 會員在新版刪掉的（beta_audits 有 user: 的 deleted 紀錄）：用 $key 從刪除前的內容算出比對用的鍵
    // 回寫只會把舊站日記設成隱藏、好友回寫可能還沒送到；不擋的話下一輪匯入會把它們「救回來」（小布 11/21 審查 🟠2）
    private function deletedInNewSite(string $table, callable $key): array
    {
        $out = [];
        foreach (DB::table('beta_audits')->where('table_name', $table)->where('action', 'deleted')->where('actor', 'like', 'user:%')->pluck('before') as $b) {
            $k = $key(json_decode((string) $b, true) ?: []);
            if ($k !== null) {
                $out[$k] = true;
            }
        }

        return $out;
    }

    private function changedInNewSite(int $diaryId): bool
    {
        return DB::table('beta_audits')->where('table_name', 'diaries')->where('record_id', (string) $diaryId)->where('actor', 'like', 'user:%')->exists();
    }

    // 舊站刪日記是整筆刪掉（member/delete_diary.php），增量看不到。匯出時記下「這次涵蓋的作者」（他們的日記這次是全部）：
    // 新版裡這些作者、從舊站搬來、這次沒出現的 → 舊站已經刪了，新版也刪。新版改過的不刪；一次超過 MAX_DELETE 篇就不刪、只警告
    private function deleteGoneDiaries(array $seen): void
    {
        $owners = $this->manifest['diary_owners'] ?? null;
        if (! is_array($owners)) {
            return; // 全量匯出沒有名單：不在這裡刪（全量對帳另外做）
        }
        $userIds = array_values(array_filter(array_map(fn ($o) => $this->users[(int) $o] ?? null, $owners)));
        if ($userIds === []) {
            return;
        }
        $gone = DB::table('diaries')->where('legacy_source', 'diary')->whereIn('user_id', $userIds)
            ->whereNotIn('legacy_id', array_keys($seen) ?: [0])->pluck('id')
            ->reject(fn ($id) => $this->changedInNewSite((int) $id))->values();
        if ($gone->count() > self::MAX_DELETE) {
            $this->warn(sprintf('舊站好像刪了 %d 篇日記，超過 %d 篇，這次不刪（請人看過）', $gone->count(), self::MAX_DELETE));

            return;
        }
        foreach ($gone as $id) {
            \App\Models\Diary::whereKey($id)->first()?->delete(); // 用 model 刪：留言、禱告、照片跟新版自己刪的一樣處理
        }
        $this->stats['diary']['deleted'] = $gone->count();
    }

    private function replies(string $dir, string $kind, string $parentKind): void
    {
        $this->start($kind);
        $parents = DB::table('diaries')->where('legacy_source', $parentKind)->pluck('id', 'legacy_id')->all();
        $have = $this->have('diary_comments', $kind);
        foreach ($this->rows("{$dir}/{$kind}.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats[$kind]['exists']++;

                continue;
            }
            if ((int) ($r['status'] ?? 0) < 0) {
                $this->skip($kind, '後台隱藏');

                continue;
            }
            $diary = $parents[(int) $r['parent']] ?? null;
            $user = $this->users[(int) $r['owner']] ?? null;
            $body = trim((string) ($r['body'] ?? ''));
            if (! $diary || ! $user || $body === '') {
                $this->skip($kind, ! $diary ? '日記沒搬進來' : (! $user ? '回覆的人沒搬進來' : '沒有內容'));

                continue;
            }
            if ($this->option('dry-run')) {
                $this->stats[$kind]['new']++;

                continue;
            }
            $at = $this->time($r['at'] ?? null) ?? now();
            DB::table('diary_comments')->insert([
                'legacy_source' => $kind, 'legacy_id' => $id, 'diary_id' => $diary, 'user_id' => $user,
                'body' => $body, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $this->stats[$kind]['new']++;
        }
    }

    private function start(string $kind): void
    {
        $this->stats[$kind] = ['new' => 0, 'exists' => 0, 'skip' => []];
    }

    private function have(string $table, string $source): array
    {
        return DB::table($table)->where('legacy_source', $source)->pluck('legacy_id')->flip()->all();
    }

    private function friends(string $dir): void
    {
        $this->start('friend');
        $legacy = []; // "低-高" => 舊站等級（全量時用來對帳）
        $removedHere = $this->deletedInNewSite('friendships', fn (array $b) => isset($b['user_id'], $b['friend_id']) ? "{$b['user_id']}-{$b['friend_id']}" : null);
        foreach ($this->rows("{$dir}/friend.jsonl") as $r) {
            $a = $this->users[(int) $r['a']] ?? null;
            $b = $this->users[(int) $r['b']] ?? null;
            $level = (int) $r['level'];
            if (! $a || ! $b || $a === $b || $level < 1 || $level > 3) {
                $this->skip('friend', ! $a || ! $b ? '有一方沒搬進來' : '資料不對');

                continue;
            }
            [$low, $high] = [min($a, $b), max($a, $b)];
            $legacy["{$low}-{$high}"] = max($legacy["{$low}-{$high}"] ?? 0, $level);
            if (DB::table('friendships')->where('user_id', $low)->where('friend_id', $high)->exists()) {
                $this->stats['friend']['exists']++;

                continue;
            }
            if (isset($removedHere["{$low}-{$high}"])) {
                $this->skip('friend', '會員在新版解除或封鎖了');

                continue;
            }
            if (! $this->option('dry-run')) {
                // 舊站沒有成為好友的日期，用搬家這天（好友週年會從這天算）
                DB::table('friendships')->insert(['user_id' => $low, 'friend_id' => $high, 'level' => $level, 'leveled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->stats['friend']['new']++;
        }
        if ($this->option('update-from-legacy') && ! $this->option('dry-run') && ($this->manifest['since'] ?? null) === null && is_file("{$dir}/friend.jsonl")) {
            $this->reconcileFriends($legacy);
        }
    }

    // 好友每天全量對帳（舊站 relationship 沒有時間欄，增量看不到；Asana 1220564106252789）：
    // 兩邊都是舊站會員的好友，舊站等級變了 → 跟著改；舊站已經不是好友 → 新版也解除。
    // 會員在新版升級、解除、新加過的（beta_audits 有 user: 紀錄）以新版為準；一次解除超過 MAX_DELETE 對就不做、只警告
    private function reconcileFriends(array $legacy): void
    {
        $legacyUsers = array_flip(array_values($this->users));
        $touched = DB::table('beta_audits')->where('table_name', 'friendships')->where('actor', 'like', 'user:%')->pluck('record_id')->flip()->all();
        $gone = [];
        $changed = 0;
        foreach (\App\Models\Friendship::query()->cursor() as $f) {
            if (! isset($legacyUsers[$f->user_id], $legacyUsers[$f->friend_id]) || isset($touched[(string) $f->id])) {
                continue;
            }
            $want = $legacy["{$f->user_id}-{$f->friend_id}"] ?? null;
            if ($want === null) {
                $gone[] = $f;
            } elseif ($want !== (int) $f->level) {
                $f->forceFill(['level' => $want, 'leveled_at' => now()])->save();
                $changed++;
            }
        }
        if (count($gone) > self::MAX_DELETE) {
            $this->warn(sprintf('舊站好像解除了 %d 對好友，超過 %d 對，這次不解除（請人看過）', count($gone), self::MAX_DELETE));
            $gone = [];
        }
        foreach ($gone as $f) {
            $f->delete();
        }
        $this->stats['friend']['updated'] = $changed;
        $this->stats['friend']['deleted'] = count($gone);
    }

    private function guestbook(string $dir): void
    {
        $this->start('guestbook');
        $have = $this->have('notes', 'guestbook');
        $haveReply = $this->have('notes', 'guestbook_reply');
        $batch = [];
        foreach ($this->rows("{$dir}/guestbook.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            $from = $this->users[(int) $r['from']] ?? null;
            $to = $this->users[(int) $r['to']] ?? null;
            if (! $from || ! $to || $from === $to) {
                $this->skip('guestbook', $from === $to && $from ? '自己留給自己' : '有一方沒搬進來');

                continue;
            }
            $at = $this->time($r['at'] ?? null) ?? now();
            // 留言：留言者 → 頁主；回覆：頁主 → 留言者
            $parts = [['guestbook', $have, $from, $to, $r['body'] ?? '', $at], ['guestbook_reply', $haveReply, $to, $from, $r['reply'] ?? '', $this->time($r['reply_at'] ?? null) ?? $at]];
            foreach ($parts as [$src, $seen, $sender, $recipient, $body, $when]) {
                $body = trim((string) $body);
                if ($body === '') {
                    continue;
                }
                if (isset($seen[$id])) {
                    $this->stats['guestbook']['exists']++;

                    continue;
                }
                $batch[] = ['legacy_source' => $src, 'legacy_id' => $id, 'sender_id' => $sender, 'recipient_id' => $recipient, 'body' => $body,
                    'read_at' => $when, 'created_at' => $when, 'updated_at' => $when];
                $this->stats['guestbook']['new']++;
            }
            if (count($batch) >= 500) {
                $this->flush('notes', $batch);
            }
        }
        $this->flush('notes', $batch);
        \App\Models\Note::assignLegacyThreads(); // 整批寫入的沒有 thread_id：留言當主題、回覆掛到同一個 legacy_id 的留言下面
    }

    private function album(string $dir): void
    {
        $this->start('album');
        $have = $this->have('album_photos', 'photo');
        $count = DB::table('album_photos')->where('status', '!=', 'rejected')->groupBy('user_id')->selectRaw('user_id, COUNT(*) n')->pluck('n', 'user_id')->all();
        foreach ($this->rows("{$dir}/album.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats['album']['exists']++;

                continue;
            }
            $user = $this->users[(int) $r['owner']] ?? null;
            if (! $user) {
                $this->skip('album', '會員沒搬進來');

                continue;
            }
            if (($count[$user] ?? 0) >= \App\Models\AlbumPhoto::MAX) {
                $this->skip('album', '相簿滿了（9 張）');

                continue;
            }
            $rel = (string) ($r['image'] ?? '');
            if (! \App\Support\PhotoStore::isLegacy($rel) && (! preg_match('#^images/album_\d+\.img$#', $rel) || ! is_file("{$dir}/{$rel}"))) {
                $this->skip('album', '沒有照片檔');

                continue;
            }
            if ($this->option('dry-run')) {
                $this->stats['album']['new']++;
                $count[$user] = ($count[$user] ?? 0) + 1;

                continue;
            }
            $path = $this->image($dir, $rel, 'album/');
            if (! $path) {
                $this->skip('album', '照片讀不出來');

                continue;
            }
            $this->insertOrDropFile('album_photos', ['legacy_source' => 'photo', 'legacy_id' => $id, 'user_id' => $user, 'path' => $path, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()], $path);
            $count[$user] = ($count[$user] ?? 0) + 1;
            $this->stats['album']['new']++;
        }
    }

    private function dates(string $dir): void
    {
        $this->start('date');
        $have = $this->have('meetups', 'private_date');
        foreach ($this->rows("{$dir}/date.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats['date']['exists']++;

                continue;
            }
            $from = $this->users[(int) $r['from']] ?? null;
            $to = $this->users[(int) $r['to']] ?? null;
            $on = $this->time($r['date'] ?? null);
            if (! $from || ! $to || ! $on) {
                $this->skip('date', ! $on ? '沒有約會日期' : '有一方沒搬進來');

                continue;
            }
            $msg = trim((string) ($r['result_msg'] ?? ''));
            $expired = (int) $r['result'] === -2 && str_contains($msg, '超過約會時間未收到答覆');
            $status = match ((int) $r['result']) { 1, 2 => 'accepted', -1 => 'declined', -2 => $expired ? 'pending' : 'cancelled', 3 => 'attended', default => 'pending' };
            if ($this->option('dry-run')) {
                $this->stats['date']['new']++;

                continue;
            }
            $at = $this->time($r['at'] ?? null) ?? $on;
            $resultAt = $this->time($r['result_at'] ?? null);
            DB::table('meetups')->insert([
                'legacy_source' => 'private_date', 'legacy_id' => $id, 'sender_id' => $from, 'recipient_id' => $to,
                'meet_on' => $on->toDateString(), 'meet_time' => self::time24((string) ($r['time'] ?? '')),
                'place' => mb_substr(trim((string) ($r['place'] ?? '')) ?: '（舊站沒有填）', 0, 100),
                'activity' => self::activityKey((string) ($r['activity'] ?? '')),
                'company' => str_contains((string) ($r['single'] ?? ''), '單獨') ? 'alone' : 'friends',
                'message' => mb_substr(trim((string) ($r['message'] ?? '')), 0, 1000) ?: null,
                'status' => $status,
                // 接受、婉拒時寫的話放 reply；取消、出席的說明放 closing_note（舊站同一欄）
                'reply' => in_array($status, ['accepted', 'declined'], true) && $msg !== '' ? mb_substr($msg, 0, 500) : null,
                'closing_note' => in_array($status, ['cancelled', 'attended'], true) && $msg !== '' ? mb_substr($msg, 0, 500) : null,
                'responded_at' => $status !== 'pending' ? $resultAt : null,
                'closed_at' => in_array($status, ['cancelled', 'attended'], true) ? $resultAt : null,
                'created_at' => $at, 'updated_at' => $resultAt ?? $at,
            ]);
            $this->stats['date']['new']++;
        }
    }

    // 約會留言板（舊站 private_date_guestbook；熊叔叔 12/9「約會也要有留言板」，Asana 1221307820507553）
    // 用 dateid 對到上面搬好的約會；約會或留言的人沒搬進來、留言的人不是約會雙方的都略過
    private function dateMessages(string $dir): void
    {
        $this->start('dateguestbook');
        $have = $this->have('meetup_messages', 'private_date_guestbook');
        $meetups = DB::table('meetups')->where('legacy_source', 'private_date')->get(['id', 'legacy_id', 'sender_id', 'recipient_id'])->keyBy('legacy_id');
        $batch = [];
        foreach ($this->rows("{$dir}/dateguestbook.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats['dateguestbook']['exists']++;

                continue;
            }
            $m = $meetups[(int) ($r['date'] ?? 0)] ?? null;
            $user = $this->users[(int) ($r['from'] ?? 0)] ?? null;
            $body = trim((string) ($r['body'] ?? ''));
            if (! $m || ! $user || $body === '') {
                $this->skip('dateguestbook', ! $m ? '約會沒搬進來' : (! $user ? '留言的人沒搬進來' : '沒有內容'));

                continue;
            }
            if (! in_array($user, [(int) $m->sender_id, (int) $m->recipient_id], true)) {
                $this->skip('dateguestbook', '留言的人不是約會雙方');

                continue;
            }
            $at = $this->time($r['at'] ?? null) ?? now();
            $batch[] = ['legacy_source' => 'private_date_guestbook', 'legacy_id' => $id, 'meetup_id' => $m->id, 'user_id' => $user,
                'body' => $body, 'created_at' => $at, 'updated_at' => $at];
            $this->stats['dateguestbook']['new']++;
            if (count($batch) >= 500) {
                $this->flush('meetup_messages', $batch);
            }
        }
        $this->flush('meetup_messages', $batch);
    }

    private function testimonies(string $dir): void
    {
        $this->start('testi');
        $have = $this->have('love_stories', 'testi');
        foreach ($this->rows("{$dir}/testi.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats['testi']['exists']++;

                continue;
            }
            $body = trim((string) ($r['body'] ?? ''));
            if ($body === '') {
                $this->skip('testi', '沒有內容');

                continue;
            }
            $status = match ((int) $r['status']) { 1 => 'approved', 0 => 'pending', default => 'rejected' };
            if ($this->option('dry-run')) {
                $this->stats['testi']['new']++;

                continue;
            }
            // 隱藏的（-1）照片也搬，管理員以後要重新公開時才有照片
            $path = $this->image($dir, (string) ($r['image'] ?? ''), 'love/');
            $at = $this->time($r['at'] ?? null) ?? now();
            $this->insertOrDropFile('love_stories', [
                'legacy_source' => 'testi', 'legacy_id' => $id,
                'submitter_id' => $this->users[(int) $r['owner']] ?? null, 'male_id' => $this->users[(int) $r['male']] ?? null, 'female_id' => $this->users[(int) $r['female']] ?? null,
                'title' => mb_substr(trim((string) ($r['title'] ?? '')) ?: '愛的見證', 0, 50), 'body' => $body, 'photo_path' => $path,
                'status' => $status, 'approved_at' => $status === 'approved' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
            ], $path);
            $this->stats['testi']['new']++;
        }
    }

    private function amens(string $dir): void
    {
        if (! is_file("{$dir}/aman.jsonl")) {
            return;
        }
        $this->start('aman');
        $parents = [
            1 => DB::table('diaries')->where('legacy_source', 'diary')->pluck('id', 'legacy_id')->all(),
            7 => DB::table('diaries')->where('legacy_source', 'pray')->pluck('id', 'legacy_id')->all(),
        ];
        $have = [];
        foreach (DB::table('diary_prayers')->select('diary_id', 'user_id')->cursor() as $p) {
            $have["{$p->diary_id}-{$p->user_id}"] = true;
        }
        $undone = $this->deletedInNewSite('diary_prayers', fn (array $b) => isset($b['diary_id'], $b['user_id']) ? "{$b['diary_id']}-{$b['user_id']}" : null);
        $fresh = [];
        $batch = [];
        $now = now();
        foreach ($this->rows("{$dir}/aman.jsonl") as $r) {
            $type = (int) ($r['type'] ?? 0);
            if (! isset($parents[$type])) {
                $this->skip('aman', '不是日記或代禱');

                continue;
            }
            $diary = $parents[$type][(int) ($r['item'] ?? 0)] ?? null;
            $user = $this->users[(int) ($r['owner'] ?? 0)] ?? null;
            if (! $diary || ! $user) {
                $this->skip('aman', ! $diary ? '日記沒搬進來' : '按的人沒搬進來');

                continue;
            }
            $k = "{$diary}-{$user}";
            if (isset($have[$k])) {
                $this->stats['aman']['exists']++;

                continue;
            }
            if (isset($fresh[$k])) {
                $this->skip('aman', '舊站重複');

                continue;
            }
            if (isset($undone[$k])) {
                $this->skip('aman', '會員在新版取消了');

                continue;
            }
            $fresh[$k] = true;
            $batch[] = ['diary_id' => $diary, 'user_id' => $user, 'created_at' => $now, 'updated_at' => $now];
            if (count($batch) >= 1000) {
                $this->flushIgnore('aman', 'diary_prayers', $batch);
            }
        }
        $this->flushIgnore('aman', 'diary_prayers', $batch);
    }

    private function gifts(string $dir): void
    {
        if (! is_file("{$dir}/gift.jsonl")) {
            return;
        }
        $this->start('gift');
        $have = DB::table('gifts')->whereNotNull('legacy_id')->pluck('opened_at', 'legacy_id')->map(fn ($v) => $v !== null)->all();
        $max = 2 * count(\App\Models\Gift::ITEMS);
        $batch = [];
        $opened = [];
        $sameDay = []; // 新版一人一天只能送同一人一份（唯一索引）：舊站同一天重複的先在這裡擋、另外計數（小布 11/24 審查 c）
        foreach ($this->rows("{$dir}/gift.jsonl") as $r) {
            $id = (int) $r['legacy_id'];
            if (isset($have[$id])) {
                $this->stats['gift']['exists']++;
                if (! empty($r['open']) && ! $have[$id]) {
                    $opened[$id] = $this->time($r['open_at'] ?? null) ?? now(); // 舊站後來打開了 → 新版也標已讀
                }

                continue;
            }
            $from = $this->users[(int) ($r['from'] ?? 0)] ?? null;
            $to = $this->users[(int) ($r['to'] ?? 0)] ?? null;
            $old = (int) ($r['item'] ?? 0);
            $on = $this->time($r['on'] ?? null) ?? $this->time($r['at'] ?? null);
            if (! $from || ! $to || $from === $to || $old < 1 || $old > $max || ! $on) {
                $this->skip('gift', ! $from || ! $to ? '有一方沒搬進來' : ($from === $to ? '送給自己' : ($on ? '禮物編號不對' : '沒有送出日期')));

                continue;
            }
            $day = "{$from}-{$to}-" . $on->toDateString();
            if (isset($sameDay[$day])) {
                $this->skip('gift', '舊站同一天重複');

                continue;
            }
            $sameDay[$day] = true;
            $at = $this->time($r['at'] ?? null) ?? $on;
            $batch[] = [
                'legacy_id' => $id, 'sender_id' => $from, 'recipient_id' => $to, 'item' => self::giftItem($old),
                'message' => mb_substr(trim((string) ($r['message'] ?? '')), 0, 60), 'sent_on' => $on->toDateString(),
                'opened_at' => ! empty($r['open']) ? ($this->time($r['open_at'] ?? null) ?? $at) : null,
                'created_at' => $at, 'updated_at' => $at,
            ];
            if (count($batch) >= 1000) {
                $this->flushIgnore('gift', 'gifts', $batch, '同一天新版已經送過');
            }
        }
        $this->flushIgnore('gift', 'gifts', $batch, '同一天新版已經送過');
        if ($opened && ! $this->option('dry-run')) {
            $n = 0;
            foreach ($opened as $id => $t) {
                $n += DB::table('gifts')->where('legacy_id', $id)->whereNull('opened_at')->update(['opened_at' => $t]);
            }
            $this->stats['gift']['updated'] = $n;
        }
    }

    // 舊站 24 種禮物 → 新版 12 種：二換一，舊 1、2 → 新 1，舊 3、4 → 新 2 … 舊 23、24 → 新 12（熊叔叔 11/24）
    public static function giftItem(int $old): int
    {
        return intdiv($old + 1, 2);
    }

    // 有唯一索引擋著的批次：撞到的（同時有人在新版按了／送了）略過，算進 $why
    // --dry-run 不寫資料庫、整批算成可以匯入，所以正式跑的「匯入」可能比試跑少（小布 11/24 審查 c）
    private function flushIgnore(string $kind, string $table, array &$batch, string $why = '新版剛好也有'): void
    {
        if (! $batch) {
            return;
        }
        $n = $this->option('dry-run') ? count($batch) : DB::table($table)->insertOrIgnore($batch);
        $this->stats[$kind]['new'] += $n;
        if (count($batch) > $n) {
            $this->stats[$kind]['skip'][$why] = ($this->stats[$kind]['skip'][$why] ?? 0) + count($batch) - $n;
        }
        $batch = [];
    }

    // 舊站時間「9:30 AM」→「09:30」（新版每 30 分鐘一格，不是整點／半點的取前一格）
    public static function time24(string $t): string
    {
        if (! preg_match('/^\s*(\d{1,2}):(\d{2})\s*([AP]M)?\s*$/i', $t, $m)) {
            return '10:00';
        }
        $h = (int) $m[1] % 12 + (strtoupper($m[3] ?? '') === 'PM' ? 12 : 0);
        if (! isset($m[3]) || $m[3] === '') {
            $h = (int) $m[1];
        }

        return sprintf('%02d:%02d', min($h, 23), (int) $m[2] >= 30 ? 30 : 0);
    }

    public static function activityKey(string $text): string
    {
        foreach (\App\Models\Meetup::ACTIVITIES as $key => $label) {
            if ($text !== '' && str_contains($text, mb_substr($label, 0, 2))) {
                return $key;
            }
        }

        return 'special'; // 對不到的當「特別聚會」
    }

    private function flush(string $table, array &$batch): void
    {
        if ($batch && ! $this->option('dry-run')) {
            DB::table($table)->insert($batch);
        }
        $batch = [];
    }

    // 一行一筆讀 JSONL，不整包讀進記憶體
    private function rows(string $file): \Generator
    {
        if (! is_file($file)) {
            return;
        }
        $fh = fopen($file, 'r');
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (is_array($r) && isset($r['legacy_id'])) {
                yield $r;
            }
        }
        fclose($fh);
    }

    // 匯出檔裡的照片 → 重新轉成 JPEG（最長邊 1200、拿掉 EXIF）放進 avatars 磁碟；不是 images/xxx_數字.img 或讀不出來就 null
    // legacy:<目錄>/<檔名>（匯出時加 --photo-ref）：舊站 R2 原檔直接用、不轉檔不另存（熊叔叔 11/22 選甲）
    private function image(string $dir, string $rel, string $prefix = ''): ?string
    {
        if (\App\Support\PhotoStore::isLegacy($rel)) {
            foreach (['member_photo/image', 'diary_pic', 'member_photo/testi_pic'] as $d) {
                if (str_starts_with($rel, "legacy:{$d}/")) {
                    $ref = \App\Support\PhotoStore::legacyRef($d, substr($rel, strlen("legacy:{$d}/")));

                    return $ref === $rel ? $ref : null;
                }
            }

            return null;
        }
        if (! preg_match('#^images/[a-z]+_\d+\.img$#', $rel) || ! is_file("{$dir}/{$rel}")) {
            return null;
        }
        try {
            $jpeg = AvatarImage::fit("{$dir}/{$rel}", 1200);
        } catch (RuntimeException) {
            return null;
        }
        $path = $prefix . Str::random(40) . '.jpg';
        Storage::disk('avatars')->put($path, $jpeg);

        return $path;
    }

    // 寫資料失敗（例如同時跑兩次撞到唯一索引）就把剛存的照片刪掉，不留沒人用的檔案
    private function insertOrDropFile(string $table, array $row, ?string $path): void
    {
        try {
            DB::table($table)->insert($row);
        } catch (Throwable $e) {
            if ($path) {
                \App\Support\PhotoStore::delete($path, 'import_rollback');
            }
            throw $e;
        }
    }

    private function time(?string $t): ?Carbon
    {
        if (! $t) {
            return null;
        }
        try {
            return Carbon::parse($t, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private function skip(string $kind, string $why): void
    {
        $this->stats[$kind]['skip'][$why] = ($this->stats[$kind]['skip'][$why] ?? 0) + 1;
    }

    private function skipText(array $skip): string
    {
        return $skip ? implode('、', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($skip), $skip)) : '沒有';
    }
}
