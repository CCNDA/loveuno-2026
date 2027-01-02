<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Models\User;
use App\Support\AvatarImage;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// 匯入 tools/legacy_export.php 在 vm10 匯出的「指定會員」（熊叔叔 10/29 指定的協會同工帳號，Asana 1215470856990770）。
// - 密碼在匯出時就已經雜湊，這裡直接存雜湊
// - 照片照上傳的規矩重做成 600×600 JPEG（拿掉 EXIF）；狀態是 pending，要管理員審核才給其他會員看
// - 不是示範資料（is_demo=false），重種示範資料不會刪到；email 已驗證（舊站會員）
// - 舊站狀態（熊叔叔 10/30「3都搬」）：2 交友會員、4 社群會員、6 特約作者 → 一般會員；1／3／5 還沒啟用 → 要重新驗證 email；
//   負數 → 停權（suspended_at、is_active = false，不能登入）；0、9 等其他值照舊站 member/login.php 可以登入 → 一般會員。
//   例外：status = -1 且 complete1 = -1 是舊站排程「兩年沒登入關閉」（h2019/check_mail_queue.php），不是封鎖
//   （管理員封鎖是 status * -1，complete1 不動）→ 一般會員、可以登入，記 legacy_dormant（熊叔叔 2026-12-07 TG 甲）；
//   新狀態做好之前先藏起來（legacy_dormant_hidden：別人列表、個人頁都看不到，跟舊站一樣），本人登入就重新出現。
//   -1／-1 還要有舊站「兩年沒登入通知已寄出」的紀錄、之後也沒被管理員動過才算（closedByDormantCron）；新版最近登入過的不藏（hideDormant）。
//   匯出檔沒有 complete1（舊版匯出）就分不出來，照舊當停權。
//   export.json 沒有 status（舊版匯出）就當 2。
// - 最後登入時間：舊站 basic.login_date（台北時間字串；0000-00-00 是從沒登入過）→ users.last_login_at，
//   新版已經有比較新的登入時間就不蓋。
// - 已經搬過的會員（同一個 legacy_id）不再改：會員在新版改過的名字、email、密碼、檔案都不會被蓋回去（要重搬用 --refresh）
// - 手機（熊叔叔 10/29「2d手機號碼一起搬」）：舊站認證過的號碼和認證日一起搬，超過 12 個月的登入時要重新認證；
//   舊站沒有認證過的要在新版認證。同一支手機已經在別的帳號就不搬（一支手機一個帳號，「2c」），印編號。
//   export.json 沒有 phone 欄位（舊版匯出、或唯讀帳號沒有 certification 權限）就照以前：先當作已認證。
// 不印 email、密碼，只印編號與筆數。
class ImportLegacyExport extends Command
{
    protected $signature = 'legacy:import-export {dir : legacy_export.php 的輸出目錄} {--dry-run : 只檢查，不寫入} {--refresh : 已經搬過的也照匯出檔重寫（只在正式切換前演練用）} {--update-from-legacy : 公測增量：已經搬過的，用舊站的值更新新版沒改過的欄位}';

    protected $description = '匯入在舊站匯出的指定會員（帳號、個人檔案、主照）';

    /** @var int[] 新版編號已被占用、只好用自動編號的舊站會員 */
    private array $idTaken = [];

    /** @var int[] 增量同步想補手機、但那支號碼已經在別的帳號的舊站會員 */
    private array $phoneTakenOnUpdate = [];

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
        if ($this->option('update-from-legacy') && ! config('loveuno.beta_audit')) {
            // 分辨「會員在新版改過」靠 beta_audits；沒開就會把新版的修改蓋掉
            $this->error('--update-from-legacy 要在 BETA_AUDIT=true 的站才能用（靠寫入紀錄分辨新版改過的）。');

            return self::FAILURE;
        }
        $dir = rtrim($this->argument('dir'), '/');
        $json = @file_get_contents("{$dir}/export.json");
        $data = $json ? json_decode($json, true) : null;
        if (! is_array($data) || ! isset($data['members']) || ! is_array($data['members'])) {
            $this->error('讀不到 export.json，或格式不對。');

            return self::FAILURE;
        }

        $done = [];
        $skipped = [];
        $phoneSkipped = [];
        $photoNotReviewed = [];
        $existing = 0;
        $updated = 0;
        $placeholder = \Illuminate\Support\Facades\Hash::make(Str::random(40));
        foreach ($data['members'] as $m) {
            $id = (int) ($m['legacy_id'] ?? 0);
            $hash = (string) ($m['password_hash'] ?? '');
            $email = mb_strtolower(trim((string) ($m['email'] ?? '')));
            if ($id < 1000000 || $email === '' || ! str_starts_with($hash, '$2y$')) {
                $skipped[] = "{$id}（資料不完整）";

                continue;
            }
            if (User::where('email', $email)->where(fn ($w) => $w->whereNull('legacy_id')->orWhere('legacy_id', '<>', $id))->exists()) {
                $skipped[] = "{$id}（email 已被別的帳號用了）";

                continue;
            }
            // 已經搬過的：會員可能在新版改過名字、email、密碼，不要蓋回舊站的（審查 10/30）
            if (! $this->option('refresh') && ($had = User::withoutGlobalScopes()->where('legacy_id', $id)->first())) {
                $existing++;
                if ($this->option('update-from-legacy') && ! $this->option('dry-run') && DB::transaction(fn () => $this->updateFromLegacy($had, $m))) {
                    $updated++;
                }
                // 積點每次都照舊站餘額更新結轉那一筆（熊叔叔 11/22「點數也一樣」）
                if ($this->option('update-from-legacy') && ! $this->option('dry-run') && $had->deleted_at === null && array_key_exists('coin', $m)) {
                    self::syncLegacyPoints($had->id, (int) $m['coin']);
                }

                continue;
            }
            if ($this->option('dry-run')) {
                $done[] = $id;

                continue;
            }

            DB::transaction(function () use ($m, $id, $email, $hash, $dir, $placeholder, &$phoneSkipped, &$photoNotReviewed) {
                $user = User::firstOrNew(['legacy_id' => $id]);
                if ($user->deleted_at !== null) {
                    return; // 會員自己註銷了：不要再匯回來
                }
                $nick = trim((string) ($m['nickname'] ?? ''));
                $user->name = $nick !== '' ? mb_substr($nick, 0, 50) : '會員' . $id;
                $user->email = $email;
                $user->is_demo = false;
                if (! $user->exists) {
                    // 註冊日期沿用舊站（熊叔叔 11/24 TG 甲；舊站是台北時間字串，新版 app.timezone 也是台北）
                    if (preg_match('/^(199\d|20\d\d)-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ($m['join_date'] ?? ''))) {
                        $user->created_at = $m['join_date'];
                    }
                    // 會員編號沿用舊站（熊叔叔 11/22 TG「會員編號應該要沿用吧」）：新版的編號已經被別人用掉才退回自動編號，並記下來
                    if (! User::whereKey($id)->exists()) {
                        $user->id = $id;
                    } else {
                        $this->idTaken[] = $id;
                    }
                    // 欄位不能空，先放一個佔位的雜湊，下一行換成匯出的雜湊。佔位雜湊整批只算一次：
                    // 原本每位都 Hash::make(亂數)，bcrypt 一位 0.2 秒，演練 1,203 位要 242 秒、2 萬位要一個多小時（10/31 演練發現）
                    $user->password = $placeholder;
                }
                $user->profile_completed_at ??= now(); // 舊站已經是會員，不走新會員開通流程（2026-12-21）
                $user->save();
                // 直接寫雜湊（不經過 hashed cast，避免被再雜湊一次）
                $status = (int) ($m['status'] ?? 2);
                $kind = self::memberKind($m, $user->id);
                DB::table('users')->where('id', $user->id)->update([
                    'password' => $hash,
                    'legacy_status' => $status,
                    'legacy_dormant' => $kind === 'dormant',
                    // 別人看不到，等他回來登入（跟舊站一樣）；新版最近登入過的不藏（--refresh 重搬時才會遇到）
                    'legacy_dormant_hidden' => $kind === 'dormant' && self::hideDormant($user->last_login_at, $m),
                    // 舊站交友檔案沒完成或本人關閉：別人看不到（熊叔叔 2026-12-12 TG 甲）。匯出檔沒有 complete1 就不藏
                    'legacy_profile_hidden' => self::profileHidden($m, $kind, $opened = self::profileOpenedAt($user, $m)) ?? false,
                    'legacy_profile_state' => is_numeric($m['complete1'] ?? null) ? (int) $m['complete1'] : null,
                    'legacy_profile_opened_at' => $opened,
                    // 未啟用的不幫他驗證（舊站本來就還沒啟用）；新版已經驗證過的不改回去
                    'email_verified_at' => $kind === 'unverified' ? $user->email_verified_at : ($user->email_verified_at ?? now()),
                ]);
                self::syncLastLogin($user->id, $m);
                self::syncInactiveStage($user->id, $m);
                if ($kind === 'suspended') {
                    DB::table('users')->where('id', $user->id)->whereNull('suspended_at')->update([
                        'suspended_at' => now(), 'is_active' => false,
                        'suspend_kind' => self::suspendKind($status), 'suspended_reason' => self::legacyReason($m),
                    ]);
                }
                if (! array_key_exists('phone', $m)) {
                    DB::table('users')->where('id', $user->id)->whereNull('phone_verified_at')->update(['phone_verified_at' => now()]);
                } elseif ($user->phone === null && $user->phone_manual_at === null) { // 新版已經認證過號碼、或後台手動通過的不蓋掉
                    [$phone, $at] = $this->legacyPhone($m['phone']);
                    if ($phone !== null && User::where('phone', $phone)->whereKeyNot($user->id)->exists()) {
                        $phoneSkipped[] = $id;
                        $phone = $at = null;
                    }
                    DB::table('users')->where('id', $user->id)->update(['phone' => $phone, 'phone_verified_at' => $at]);
                }

                $profile = Profile::updateOrCreate(['user_id' => $user->id], [
                    'gender' => in_array($m['gender'] ?? '', ['男', '女'], true) ? $m['gender'] : '',
                    'birth_year' => ((int) ($m['birth_year'] ?? 0)) ?: null,
                    'live_place' => mb_substr((string) ($m['live_place'] ?? ''), 0, 20),
                    'church' => mb_substr((string) ($m['church'] ?? ''), 0, 100),
                    'church_visible' => (bool) ($m['church_visible'] ?? false),
                    'job' => mb_substr((string) ($m['job'] ?? ''), 0, 20),
                    'intro' => \App\Support\LegacyText::plain($m['intro'] ?? null), // 舊站存 <br>（熊叔叔 11/6）
                ] + self::legacyProfileFields($m['legacy_profile'] ?? []));

                $photo = (string) ($m['photo'] ?? '');
                // 舊站審核過的直接通過（熊叔叔 11/22 TG 選甲「舊站通過的直接通過」）；舊匯出檔沒有這欄 → 照舊待審
                $approved = ($m['photo_approved'] ?? false) === true;
                if (\App\Support\PhotoStore::isLegacy($photo)) {
                    // 舊站 R2 原檔直接用（熊叔叔 11/22 選甲）：路徑要合規才收
                    $ref = \App\Support\PhotoStore::legacyRef('member_photo/image', substr($photo, strlen('legacy:member_photo/image/')));
                    // 2026-12-03：這張舊站照片如果已經縮小存成新站的檔（photos:localize-big，檔名由舊站路徑算），就不要蓋回去——
                    // 不然同步一跑就改回 20～40MB 的原圖路徑，還會把新檔刪掉。會員在舊站真的換照片（$ref 不同）才照舊覆蓋。
                    if ($ref !== null && $ref === $photo && ! $approved) {
                        $photoNotReviewed[] = $id; // 沒審過、原檔在舊站公開空間：不收（見 setPhoto）
                    } elseif ($ref !== null && $ref === $photo && $profile->photo_path !== $ref && $profile->photo_review_path !== $ref
                        && ! in_array(\App\Support\PhotoStore::localizedName($ref), [$profile->photo_path, $profile->photo_review_path], true)) {
                        self::setPhoto($profile, $ref, $approved);
                    }
                } elseif ($photo !== '' && preg_match('#^photos/\d{7}\.img$#', $photo) && is_file("{$dir}/{$photo}")) {
                    try {
                        $jpeg = AvatarImage::fromUpload("{$dir}/{$photo}");
                        $path = Str::random(40) . '.jpg';
                        Storage::disk('avatars')->put($path, $jpeg);
                        self::setPhoto($profile, $path, $approved);
                    } catch (RuntimeException) {
                        $this->warn("{$id} 的照片讀不出來，略過照片");
                    }
                }
                if (array_key_exists('coin', $m)) {
                    self::syncLegacyPoints($user->id, (int) $m['coin']);
                }
            });
            $done[] = $id;
        }

        $this->info(sprintf('%s %d 位%s；%s', $this->option('dry-run') ? '可以匯入' : '已匯入', count($done),
            count($done) <= 50 ? '：' . implode(', ', $done) : '',
            $this->option('update-from-legacy') ? "已經搬過 {$existing} 位（其中 {$updated} 位用舊站的新資料更新）" : "已經搬過、沒動 {$existing} 位"));
        if ($skipped) {
            $this->warn(sprintf('略過 %d 位：%s', count($skipped), implode('；', $skipped)));
        }
        if ($this->idTaken) {
            $this->warn(sprintf('新版編號已經被占用、沒辦法沿用舊站編號的 %d 位：%s', count($this->idTaken), implode(', ', $this->idTaken)));
        }
        if ($phoneSkipped) {
            $this->warn(sprintf('手機已經在別的帳號、沒有搬的 %d 位（要在新版重新認證）：%s', count($phoneSkipped), implode(', ', $phoneSkipped)));
        }
        if ($this->phoneTakenOnUpdate) {
            $this->warn(sprintf('增量同步：舊站認證過的手機已經在別的帳號、沒有補的 %d 位（要在新版重新認證）：%s', count($this->phoneTakenOnUpdate), implode(', ', $this->phoneTakenOnUpdate)));
        }

        if ($photoNotReviewed) {
            $this->warn(sprintf('沒審過、沒有收進來的舊站照片：%d 張（請會員在新站重新上傳）：%s', count($photoNotReviewed), implode(', ', $photoNotReviewed)));
        }

        return self::SUCCESS;
    }

    // 公測增量同步（Asana 1220564106252789）：已經搬過的會員，用舊站的新值更新新版。
    // - 會員在新版自己改過的欄位（beta_audits 有 actor=user:… 的紀錄）以新版為準，不蓋
    // - 不動 email、密碼（安全相關；新版改密碼不會留內容紀錄，分不出誰新）、照片（要重新審核，另外處理）
    // - 手機只「補空的」：新版這個會員完全沒有手機資料（沒號碼、沒認證、沒手動通過），舊站有認證過 → 照初次匯入同一套規則補上。
    //   新版已經有任何手機資料就不動。起因：舊站先註冊、15 分內被同步、之後才去舊站做手機認證的會員，
    //   公測站一直沒有認證 →「認識朋友」不列（熊叔叔 2026-12-06 TG，13 位；Asana 1221213667624617）
    // - 舊站停權（status 負數）→ 新版也停權；新版註銷的不動
    // 回傳有沒有改到東西
    private function updateFromLegacy(User $user, array $m): bool
    {
        if ($user->deleted_at !== null) {
            return false;
        }
        $owned = fn (string $table, $recordId) => DB::table('beta_audits')->where('table_name', $table)->where('record_id', (string) $recordId)
            ->where('actor', 'like', 'user:%')->pluck('after')
            ->flatMap(fn ($a) => array_keys(json_decode((string) $a, true) ?: []))->unique()->all();
        $changed = false;

        $nick = trim((string) ($m['nickname'] ?? ''));
        if ($nick !== '' && ! in_array('name', $owned($user->getTable(), $user->getKey()), true) && $user->name !== mb_substr($nick, 0, 50)) {
            $user->name = mb_substr($nick, 0, 50);
            $user->save();
            $changed = true;
        }
        $status = (int) ($m['status'] ?? 2);
        // 上次同步時是舊站封鎖／停用中的人登不進新版，不會自己改暱稱回寫；這時對到的回寫只可能是新版管理員做的（例如幫他改不雅暱稱），
        // 不能拿來當「本人回寫」把封鎖解掉（小布 2026-12-07 審 a7391a1 B2）
        $kind = self::memberKind($m, $user->legacyBlocked() ? null : $user->id);
        // 上次同步已經認定是久未登入關閉、舊站還是同一個 -1／-1：照舊當久未登入。
        // 他在新版改暱稱會回寫舊站、更新 modify_date，不能因此被 closedByDormantCron 改判成封鎖而停權
        if ($kind === 'suspended' && $user->legacy_dormant && (int) $user->legacy_status === -1 && $status === -1 && (int) ($m['complete1'] ?? 0) === -1) {
            $kind = 'dormant';
        }
        $dormant = $kind === 'dormant';
        // 藏不藏：久未登入關閉、而且新版沒有比舊站關閉更新（或兩年內）的登入。last_login_at 可能已經是舊站搬來的值
        // （上次匯入的 syncLastLogin、每 15 分鐘的 legacy:sync-activity），所以 hideDormant 只認比舊站 login_date 新的才算新版登入（小雙 12/11）。
        // 小布 2026-12-07 審 febf5c2：公測期間新版登入不會寫回舊站 login_date，舊站排程照樣會把人關掉，不能因此把剛在新版登入的人藏起來
        $hide = $dormant && self::hideDormant($user->last_login_at, $m);
        // 上次同步時舊站是不是封鎖／停用中（兩年沒登入關閉不算：那種新版沒有停他，也不該被同步解掉新版後台自己停的）
        $wasLegacySuspended = $user->legacyBlocked();
        // 新版後台自己停的權（admin_actions 最後一筆停權／解除是「停權」）：同步一律不解、不改種類原因，只記舊站的值（小布 2026-12-07 S2）
        $ownSuspension = $user->suspended_at !== null && self::suspendedByNewSiteAdmin($user->id);
        if ($kind === 'suspended' && $user->suspended_at === null) {
            DB::table('users')->where('id', $user->id)->update([
                'suspended_at' => now(), 'is_active' => false, 'legacy_status' => $status, 'legacy_dormant' => false, 'legacy_dormant_hidden' => false,
                'suspend_prev_active' => (bool) $user->is_active,
                'suspend_kind' => self::suspendKind($status), 'suspended_reason' => self::legacyReason($m),
            ]);
            $changed = true;
        } elseif ($kind === 'suspended' && $wasLegacySuspended && ! $ownSuspension
            && ($user->suspend_kind !== self::suspendKind($status) || (string) $user->suspended_reason !== self::legacyReason($m) || (int) $user->legacy_status !== $status)) {
            // 舊站那邊換了種類或原因（例如封鎖 → 恢復 → 停用，或補寫原因）：跟著改。只動「上次就是舊站停的」那種
            DB::table('users')->where('id', $user->id)->update([
                'legacy_status' => $status, 'suspend_kind' => self::suspendKind($status), 'suspended_reason' => self::legacyReason($m),
            ]);
            $changed = true;
        } elseif ($kind !== 'suspended' && $wasLegacySuspended) {
            // 舊站解除了（熊叔叔 12/1：新舊站都要一樣）。只在「上次同步時舊站是停著的」才解除：
            // 新版後台自己停的（舊站狀態一直是正的）不會走到這裡，不會被同步解掉。
            // 2026-12-07 以前匯入的「兩年沒登入關閉」被當成停權（legacy_dormant 還是 false），這次匯出檔帶了 complete1 就認得出來，也走這裡解除
            if ($user->suspended_at !== null && ! $ownSuspension) {
                DB::table('users')->where('id', $user->id)->update([
                    'suspended_at' => null, 'suspended_reason' => '', 'suspend_kind' => null,
                    'is_active' => $user->suspend_prev_active ?? true, 'suspend_prev_active' => null,
                    'legacy_status' => $status, 'legacy_dormant' => $dormant, 'legacy_dormant_hidden' => $hide,
                ]);
            } else {
                DB::table('users')->where('id', $user->id)->update(['legacy_status' => $status, 'legacy_dormant' => $dormant, 'legacy_dormant_hidden' => $hide]);
            }
            $changed = true;
        } elseif (($dormant || $user->legacy_dormant) && ((int) $user->legacy_status !== $status || (bool) $user->legacy_dormant !== $dormant)) {
            // 舊站剛被排程關掉（2 → -1），或關掉後舊站後台改了狀態：只記舊站的值，不停權、也不動新版後台自己停的
            $set = ['legacy_status' => $status, 'legacy_dormant' => $dormant];
            if ((int) $user->legacy_status !== $status || ! $dormant) {
                // 藏不藏只在舊站狀態真的變了才跟著改。舊站一直是同一個關閉狀態時不碰：
                // 本人回新版登入過（登入事件清掉 legacy_dormant_hidden），每次同步都不會再把他藏回去
                $set['legacy_dormant_hidden'] = $hide;
            }
            DB::table('users')->where('id', $user->id)->update($set);
            $changed = true;
        }
        // 交友檔案沒完成／本人關閉：公測期間照舊站（他在舊站開啟或填完，下次同步就出現）。匯出檔沒有 complete1 就不動
        $opened = self::profileOpenedAt($user, $m);
        $profileHidden = self::profileHidden($m, $kind, $opened);
        if ($profileHidden !== null && ($profileHidden !== (bool) $user->legacy_profile_hidden || (int) $m['complete1'] !== $user->legacy_profile_state
            || ($opened !== null && $user->legacy_profile_opened_at === null))) {
            DB::table('users')->where('id', $user->id)->update(['legacy_profile_hidden' => $profileHidden, 'legacy_profile_state' => (int) $m['complete1'],
                'legacy_profile_opened_at' => $opened]);
            $changed = true;
        }
        if (self::syncLastLogin($user->id, $m)) {
            $changed = true;
        }
        if (self::syncInactiveStage($user->id, $m)) {
            $changed = true;
        }

        if (array_key_exists('phone', $m) && $user->phone === null && $user->phone_verified_at === null && $user->phone_manual_at === null) {
            [$phone, $at] = $this->legacyPhone($m['phone']);
            if ($at !== null) {
                if ($phone !== null && User::withoutGlobalScopes()->where('phone', $phone)->whereKeyNot($user->id)->exists()) {
                    $this->phoneTakenOnUpdate[] = (int) $user->legacy_id; // 一支手機一個帳號（10/29「2c」）
                } else {
                    DB::table('users')->where('id', $user->id)->update(['phone' => $phone, 'phone_verified_at' => $at]);
                    $changed = true;
                }
            }
        }

        $profile = $user->profile;
        if ($profile !== null) {
            $mine = $owned($profile->getTable(), $profile->getKey());
            $want = [
                'gender' => in_array($m['gender'] ?? '', ['男', '女'], true) ? $m['gender'] : $profile->gender,
                'live_place' => mb_substr((string) ($m['live_place'] ?? ''), 0, 20),
                'church' => mb_substr((string) ($m['church'] ?? ''), 0, 100),
                'church_visible' => (bool) ($m['church_visible'] ?? false),
                'job' => mb_substr((string) ($m['job'] ?? ''), 0, 20),
                'intro' => \App\Support\LegacyText::plain($m['intro'] ?? null),
            ] + self::legacyProfileFields($m['legacy_profile'] ?? []);
            // 最愛經文四欄是一組：會員在新站改過其中任一欄（例如只改節），四欄都不照舊站，免得書卷章節跟經文對不上（小布 12/23）
            $verseKeys = ['verse_book', 'verse_chapter', 'verse_verse', 'verse_text'];
            if (array_intersect($verseKeys, $mine) !== []) {
                $want = array_diff_key($want, array_flip($verseKeys));
            }
            foreach ($want as $k => $v) {
                if (! in_array($k, $mine, true)) {
                    $profile->{$k} = $v;
                }
            }
            if ($profile->isDirty()) {
                $profile->save();
                $changed = true;
            }
        }

        return $changed;
    }

    // 舊站的號碼 → [新版的寫法, 認證時間]；格式不對、沒有認證時間就 [null, null]（要在新版認證）
    private function legacyPhone(?array $p): array
    {
        if (! $p) {
            return [null, null];
        }
        [$phone] = Phone::normalize((string) ($p['country_code'] ?: '886'), (string) ($p['mobile'] ?? ''));
        $at = (string) ($p['verified_at'] ?? '');
        if ($at === '' || str_starts_with($at, '0000')) {
            return [null, null];
        }
        // 沒有號碼但有認證時間＝舊站後台「手動通過」的（只改狀態、不填號碼）：一樣算認證過，號碼留空（熊叔叔 2026-12-02）
        try {
            return [$phone, Carbon::parse($at)];
        } catch (Throwable) {
            return [null, null];
        }
    }

    // 舊站積點（熊叔叔 11/22 TG「點數也一樣，測試站需要跟舊站資料同步」）：
    // 舊站的餘額結轉成一筆「舊站積點結轉」（type legacy_carry、ref legacy-coin），每次同步把這一筆改成舊站最新的餘額，
    // 新版自己的加點／花點照留著；users.points ＝ 全部加總。紀錄 153 萬筆不搬（docs/legacy-migration.md 第一節）
    public static function syncLegacyPoints(int $userId, int $coin): void
    {
        DB::transaction(function () use ($userId, $coin) {
            DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
            $key = ['user_id' => $userId, 'type' => 'legacy_carry', 'ref' => 'legacy-coin'];
            // 建立時間只在第一次給（小布 11/22 21:43 第 3 項）；之後只改點數
            if (DB::table('point_transactions')->where($key)->exists()) {
                DB::table('point_transactions')->where($key)->where('amount', '<>', $coin)->update(['amount' => $coin, 'updated_at' => now()]);
            } else {
                DB::table('point_transactions')->insert($key + ['amount' => $coin, 'label' => '舊站積點結轉', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('users')->where('id', $userId)->update([
                'points' => (int) DB::table('point_transactions')->where('user_id', $userId)->sum('amount'),
            ]);
        });
    }

    // 舊站審核過的直接換上去；沒有審核紀錄的放送審欄位，站上不顯示。
    // 沒審過、而且原檔在舊站公開空間的不收：知道網址就打得開，不能當成「等審核、別人看不到」的照片。會員要的話在新站重新上傳
    private static function setPhoto(Profile $profile, string $path, bool $approved): void
    {
        if (! $approved && \App\Support\PhotoStore::isLegacy($path)) {
            return;
        }
        $old = [$approved ? $profile->photo_path : $profile->photo_review_path];
        // 換上通過的新照片時，更早從舊站搬來、還在等審的那張不要了（不然之後按通過會換回舊的）；會員自己在新站送審的不動
        $drop = $approved && \App\Support\PhotoStore::fromLegacy($profile->photo_review_path);
        if ($drop) {
            $old[] = $profile->photo_review_path;
        }
        $profile->forceFill($approved
            ? ['photo_path' => $path, 'photo_status' => 'approved', 'photo_updated_at' => now()]
                + ($drop ? ['photo_review_path' => null, 'photo_review_status' => '', 'photo_review_reason' => '', 'photo_review_at' => null] : [])
            : ['photo_review_path' => $path, 'photo_review_status' => 'pending', 'photo_review_reason' => '', 'photo_review_at' => now()])->save();
        foreach ($old as $o) {
            if ($o && $o !== $path) {
                \App\Support\PhotoStore::delete($o, 'import_replace', (int) $profile->user_id);
            }
        }
    }

    // 舊站 profile 其他欄位 → 新版（熊叔叔 11/22：「直接切換，舊資料都要在」「規則改變很小，只是改變名稱」）
    // 新版的選項就是照舊站做的（ProfileOptions、LoveHistory 的 key 沿用舊站欄位名），所以多半一對一；
    // 不在新版選項裡的值不收（留空，會員自己再選）；交友條件的「不拘」／空白＝沒設定；數字超出新版允許範圍的不收。
    // 沒帶 legacy_profile（11/22 以前的匯出檔）就回空陣列，什麼都不動。
    public static function legacyProfileFields(array $p): array
    {
        if ($p === []) {
            return [];
        }
        $O = \App\Support\ProfileOptions::class;
        $pick = fn ($v, array $allowed) => in_array(trim((string) $v), $allowed, true) ? trim((string) $v) : null;
        $num = fn ($v, int $lo, int $hi) => (is_numeric($v) && (int) $v >= $lo && (int) $v <= $hi) ? (int) $v : null;
        $many = function (array $vals, array $allowed) {
            $vals = array_map(fn ($v) => str_replace('中文/普通话', '中文/普通話', trim((string) $v)), $vals);
            return array_values(array_unique(array_filter($vals, fn ($v) => in_array($v, $allowed, true))));
        };
        $any = fn ($v) => in_array(trim((string) $v), ['', '不拘'], true) ? null : trim((string) $v);
        $out = [
            'real_name' => mb_substr(trim((string) ($p['realname'] ?? '')), 0, 30),
            'home_phone' => (function ($v) {   // 跟 ProfileController 同一個 regex；「分機」、中文字這類不符就留空（小布 11/22）
                $v = trim(strtr((string) $v, ['（' => '(', '）' => ')', '－' => '-', '＃' => '#', '＋' => '+']));
                return (mb_strlen($v) <= 20 && preg_match('/^[0-9+\-() #]*$/', $v)) ? $v : '';
            })($p['homephone'] ?? ''),
            'marital' => $pick($p['marriage'] ?? '', array_merge($O::MARITAL, $O::MARITAL_ADMIN)),
            'children' => $pick($p['kids'] ?? '', $O::CHILDREN),
            'faith' => $pick($p['religion'] ?? '', $O::FAITH),
            'education' => $pick($p['education'] ?? '', $O::EDUCATION),
            'blood_type' => $pick($p['blood'] ?? '', $O::BLOOD),
            'smoking' => $pick($p['smoke'] ?? '', $O::SMOKING),
            'drinking' => $pick($p['drink'] ?? '', $O::DRINKING),
            'height' => $num($p['height'] ?? null, 120, 230),   // 跟 ProfileController 驗證一致（小布 11/22：90～119 匯進來之後改資料會被擋）
            'weight' => $num($p['weight'] ?? null, 30, 200),
            'languages' => $many([$p['language1'] ?? '', $p['language2'] ?? '', $p['language3'] ?? ''], $O::LANGUAGES),
            'hobbies' => $many([$p['hobby1'] ?? '', $p['hobby2'] ?? '', $p['hobby3'] ?? ''], $O::HOBBIES),
            'sports' => $many([$p['sports1'] ?? '', $p['sports2'] ?? '', $p['sports3'] ?? ''], $O::SPORTS),
            'pref_gender' => $pick($p['hope_sex'] ?? '', ['男', '女']),
            'pref_place' => ($v = $any($p['hope_live_place'] ?? '')) === null ? null : mb_substr($v, 0, 20),
            'pref_marital' => $pick($any($p['hope_marriage'] ?? '') ?? '', $O::MARITAL),
            'pref_faith' => $pick($any($p['hope_religion'] ?? '') ?? '', $O::FAITH),
        ];
        // 年齡／身高／體重區間：兩端都在新版範圍內、而且小的在前才收（舊站有 10 歲這種值）
        foreach ([['age', 18, 99], ['height', 120, 230], ['weight', 30, 200]] as [$k, $lo, $hi]) {
            $a = $num($p["hope_{$k}1"] ?? null, $lo, $hi);
            $b = $num($p["hope_{$k}2"] ?? null, $lo, $hi);
            [$out["pref_{$k}_min"], $out["pref_{$k}_max"]] = ($a !== null && $b !== null && $a > $b) ? [null, null] : [$a, $b];
            // 剛好是舊站表單的上下限＝那一端不限 → 空白（跟回寫對稱；小布 11/24 審查 c）
            [$oldLo, $oldHi] = \App\Console\Commands\PushLegacyOutbox::HOPE_RANGE[$k];
            if ($out["pref_{$k}_min"] === $oldLo) $out["pref_{$k}_min"] = null;
            if ($out["pref_{$k}_max"] === $oldHi) $out["pref_{$k}_max"] = null;
        }
        if (preg_match('/^\d{4}-(\d{2})-(\d{2})/', (string) ($p['birthday'] ?? ''), $d) && checkdate((int) $d[1], (int) $d[2], 2000)) {   // 跟表單一樣（小布 11/22）
            $out['birth_month'] = (int) $d[1];
            $out['birth_day'] = (int) $d[2];
        }
        $verse = trim(\App\Support\LegacyText::plain($p['bible'] ?? null));
        if ($verse !== '' && $verse !== '沒有選擇最愛經句') {
            // 舊站存「經文(書卷 章:節)」：拆得出來、經文庫有那節就一起拆好；拆不出來就只放文字、書卷章節清空
            // （小雙 12/23 PR #34：不在這裡拆，每日增量同步會把 profiles:split-legacy-verse 拆好的經文蓋回舊字串，個人頁出處印兩次）
            $ref = SplitLegacyVerse::parse($verse);
            $text = $ref === null ? null : \App\Support\Bible::verse(...$ref);
            if ($text !== null) {
                [$out['verse_book'], $out['verse_chapter'], $out['verse_verse'], $out['verse_text']] = [...$ref, $text];
            } else {
                [$out['verse_book'], $out['verse_chapter'], $out['verse_verse'], $out['verse_text']] = ['', null, null, mb_substr($verse, 0, 300)];
            }
        }
        $love = [];
        foreach (\App\Support\LoveHistory::QUESTIONS as $k => [, $opts]) {
            if (($v = $pick($p[$k] ?? '', $opts)) !== null) {
                $love[$k] = $v;
            }
        }
        foreach (\App\Support\LoveHistory::TEXTS as $k => [, $max]) {
            $v = trim(\App\Support\LegacyText::plain($p[$k] ?? null));
            if ($v !== '') {
                $love[$k] = mb_substr($v, 0, $max);
            }
        }
        if ($love !== []) {
            $out['love_history'] = $love;
        }
        // 這些文字欄位資料表是 NOT NULL、預設空字串：沒對到就存空字串
        foreach (['marital', 'children', 'faith', 'education', 'blood_type', 'smoking', 'drinking', 'pref_gender', 'pref_place', 'pref_marital', 'pref_faith'] as $k) {
            $out[$k] = $out[$k] ?? '';
        }

        return $out;
    }

    // 舊站 basic.status → active（一般會員）／unverified（還沒啟用）／suspended（停權，或不明的值）
    // 舊站停著的是哪一種：-11～-16＝停用（帳號有問題，2026-12-01 舊站 v1.3.11 加的）→ hold；其他負數（封鎖、兩年沒登入關閉…）→ ban
    public static function suspendKind(int $status): string
    {
        return $status <= -11 && $status >= -16 ? 'hold' : 'ban';
    }

    // 舊站的停用原因（匯出檔有帶才有；只有停用那種才有原因）
    private static function legacyReason(array $m): string
    {
        return mb_substr(trim((string) ($m['suspend_reason'] ?? '')), 0, 200);
    }

    // dormant＝舊站排程「兩年沒登入關閉」：check_mail_queue.php 的 disabled_member() 寫 status = -1、complete1 = -1，
    // 同時把那筆 mail_queue（mclass = 3）記成 send = 1。管理員封鎖是 status * -1（2 → -2、1 → -1），complete1 不動；停用是 -11～-16。
    // 但 -1／-1 不一定是排程關的（小布 2026-12-07）：會員自己關閉檔案（member/close_file.php）也會寫 complete1 = -1，
    // 之後改 email（status 2 → 1）再被管理員封鎖（1 → -1）就是 -1／-1。所以還要有「兩年沒登入通知已寄出」的紀錄（$closedByCron）。
    // （check_status = 3 不能拿來分：clean_6month_check_status.php 半年後會把它歸 0。）
    // $complete1 是 null（舊版匯出檔沒有這欄）就分不出來，照舊當停權。
    public static function statusKind(int $status, ?int $complete1 = null, bool $closedByCron = false): string
    {
        return match (true) {
            in_array($status, [1, 3, 5], true) => 'unverified',
            $status === -1 && $complete1 === -1 && $closedByCron => 'dormant', // 新版當一般會員，可以登入
            $status < 0 => 'suspended',
            default => 'active', // 2、4、6，還有 0、9 這類舊站也能登入的
        };
    }

    // 舊站交友檔案沒完成（0）或本人關閉（-1、-2）：舊站個人頁、搜尋只列 complete1 = 1（熊叔叔 2026-12-12 TG 甲：跟舊站一樣）。
    // 兩年沒登入關閉（dormant，complete1 也是 -1）不算：那種照 legacy_dormant_hidden，本人登入新版就出現（熊叔叔 12/7）。
    // 匯出檔沒有 complete1（舊版匯出）回 null：不知道，不改。
    // 沒填完（0）的人在新版填完基本資料（legacy_profile_opened_at）就不藏（熊叔叔 2026-12-12 TG 甲），同步不會再藏回去；
    // 本人關閉（-1、-2）照舊站藏。
    // 新版「填完基本資料」的時間。已經記過就用記過的；還沒記、舊站是沒填完（0）、而且現在資料已經填完、
    // 本人在新版改過自己的個人資料（beta_audits actor = user:本人；管理員、同步都不算）→ 現在記上。
    // 補上線前就填完的人：Profile saved 只在上線後本人再存一次才會觸發（小布 12/12 審 B1）。
    // 不能看 content_updated_at：legacy:sync-activity 會把舊站 modify_date 搬進去
    private static function profileOpenedAt(User $user, array $m): mixed
    {
        if ($user->legacy_profile_opened_at !== null || ! $user->exists) {
            return $user->legacy_profile_opened_at;
        }
        if (! is_numeric($m['complete1'] ?? null) || (int) $m['complete1'] !== 0) {
            return null;
        }
        $p = Profile::where('user_id', $user->id)->first();
        if ($p === null || ! $p->basicComplete()) {
            return null;
        }
        $self = DB::table('beta_audits')->where('table_name', $p->getTable())->where('record_id', (string) $p->getKey())
            ->where('actor', 'user:' . $user->id)->exists();

        return $self ? now() : null;
    }

    private static function profileHidden(array $m, string $kind, mixed $openedOnNewSite = null): ?bool
    {
        $c1 = $m['complete1'] ?? null;
        if (! is_numeric($c1)) {
            return null;
        }
        $c1 = (int) $c1;
        if ($kind === 'dormant' || $c1 >= 1) {
            return false;
        }

        return $c1 < 0 || $openedOnNewSite === null;
    }

    private static function memberKind(array $m, ?int $userId = null): string
    {
        $c1 = $m['complete1'] ?? null;
        $status = (int) ($m['status'] ?? 2);
        $c1 = is_numeric($c1) ? (int) $c1 : null;
        // statusKind 只有 -1／-1 才看 closedByCron；其他人不用算（closedByDormantCron 會查 legacy_outbox，Asana 1221231832390321）
        $closedByCron = $status === -1 && $c1 === -1 && self::closedByDormantCron($m, $userId);

        return self::statusKind($status, $c1, $closedByCron);
    }

    // 新版後台停權後還沒在新版後台解除：MemberAdminController 停權／解除都會記 admin_actions，舊站同步來的停權不會記。
    // 看最後一筆（照 id，不比時間：admin_actions.created_at 是資料庫時間、suspended_at 是 app 時間，時區可能不同）
    private static function suspendedByNewSiteAdmin(int $userId): bool
    {
        return DB::table('admin_actions')->where('user_id', $userId)->whereIn('action', ['suspend', 'unsuspend'])
            ->orderByDesc('id')->value('action') === 'suspend';
    }

    // 舊站這次 modify_date 是新版回寫的（legacy:push-outbox 改暱稱時寫 modify_date = 當下台北時間，接著把那筆 outbox 記 sent_at = now()）。
    // 前後 5 分鐘內有這位會員送出的 User 回寫就算。比「新版最近登入過」可靠：登入可能早於排入佇列（session 一直留著），
    // 而且新版登入過的人之後被舊站管理員封鎖，modify_date 是管理員寫的、對不到回寫，照樣當封鎖。
    private static function isOwnWriteBack(?int $userId, Carbon $modified): bool
    {
        if ($userId === null) {
            return false;
        }
        $at = $modified->copy()->setTimezone(config('app.timezone'));

        return DB::table('legacy_outbox')->where('model', 'User')->where('record_id', (string) $userId)->where('status', 'sent')
            ->whereBetween('sent_at', [$at->copy()->subMinutes(5)->format('Y-m-d H:i:s'), $at->copy()->addMinutes(5)->format('Y-m-d H:i:s')])
            ->exists();
    }

    // 舊站久未登入走到第幾段 → 新版 [inactive_stage, inactive_stage_at]；沒有、或他之後回來登入過 → null。
    // 新版開 LOVEUNO_INACTIVE_STAGES_ENABLED 時，舊站已寄過的段不再寄（小布 12/20 審 c8cdee5 C；Asana 1221682184036567）。
    // 兩個來源取大的：
    //   check_status 1 半年、2 一年、3 兩年（h2019/inactive_stages.php 排信時寫；登入不會清，寄出半年後 clean_6month 歸 0）
    //   最後一封 mail_queue mclass 1／2（check_status 被歸 0 之後還留著）
    // 兩年只記到 2（一年）：新版第三段不寄信、只藏起來，記成 3 新版就不會藏他；記 2 就夠擋掉半年、一年兩封信。
    // 時間用那封信寄出（還沒寄就用排進佇列）的時間；只有 check_status、沒有對得上的信，就用舊站最後登入時間。
    // 舊站最後登入比這個時間晚＝他寄信後回來過（舊站登入不清 check_status），不帶：帶了新版 resetReturned 又會歸 0，每次同步來回翻
    public static function legacyInactiveStage(array $m): ?array
    {
        $cs = (int) ($m['check_status'] ?? 0);
        $fromStatus = $cs >= 1 && $cs <= 3 ? min($cs, InactiveStages::YEAR) : 0;
        $mailClass = (int) ($m['inactive_mail_class'] ?? 0);
        $mailAt = self::legacyTime($m['inactive_mail_sent_at'] ?? null) ?? self::legacyTime($m['inactive_mail_queued_at'] ?? null);
        $fromMail = in_array($mailClass, [InactiveStages::HALF, InactiveStages::YEAR], true) && $mailAt !== null ? $mailClass : 0;
        $stage = max($fromStatus, $fromMail);
        if ($stage === 0) {
            return null;
        }
        $login = self::legacyTime($m['login_date'] ?? null);
        // 最後一封信之後舊站登入過＝回來了，不帶（不管段數是從信還是 check_status 來的）
        if ($mailAt !== null && $login !== null && $login->gt($mailAt)) {
            return null;
        }
        if ($fromMail !== $stage) {
            // 只靠 check_status（沒有對得上的信）：時間只能用舊站最後登入，上面的「寄後登入」比不出來，
            // 改成看最後登入真的已經超過那一段的天數（小布 12/23 審 15bbab6：check_status 3＋最近登入會被誤帶）
            // 邊界跟 members:inactive-stages 的 window() 一樣算到那天結束（小雙 12/24 審 a79bae0：原本嚴最多 24 小時）
            $min = [1 => 180, 2 => 365, 3 => 730][$cs] ?? null;
            if ($login === null || $min === null || $login->gt(now()->subDays($min)->endOfDay())) {
                return null;
            }
        }
        $at = $fromMail === $stage ? $mailAt : $login;
        if ($at === null || $at->gt(now()->addHour())) {
            return null;
        }

        return [$stage, $at->setTimezone(config('app.timezone'))];
    }

    // 把舊站的段數寫進新版：只往上加、不往下改（新版自己走到的段不動）；新版有比那封信晚的登入就不帶（他回來了）。
    // 要在 syncLastLogin 之後呼叫。回傳有沒有改
    public static function syncInactiveStage(int $userId, array $m): bool
    {
        $legacy = self::legacyInactiveStage($m);
        if ($legacy === null) {
            return false;
        }
        [$stage, $at] = $legacy;
        $ts = $at->format('Y-m-d H:i:s');

        return DB::table('users')->where('id', $userId)
            ->where('inactive_stage', '<', $stage)
            ->where(fn ($w) => $w->whereNull('last_login_at')->orWhere('last_login_at', '<=', $ts))
            ->update(['inactive_stage' => $stage, 'inactive_stage_at' => $ts]) > 0;
    }

    // 舊站「Y-m-d H:i:s」台北時間字串 → Carbon；0000-00-00、空的、格式不對 → null
    private static function legacyTime(mixed $v): ?Carbon
    {
        $v = (string) ($v ?? '');
        if (! preg_match('/^(199\d|20\d\d)-\d\d-\d\d \d\d:\d\d:\d\d$/', $v)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d H:i:s', $v, 'Asia/Taipei');
        } catch (Throwable) {
            return null;
        }
    }

    // 舊站真的是排程關的：要有已寄出的兩年沒登入通知（匯出檔 dormant_queued_at／dormant_mailed_at，取最後一筆），
    // 而且排進佇列之後沒有別人動過他的帳號。舊站 12/1 起管理員封鎖／恢復／停用／改暱稱都會寫 modify_date：
    // - modify_date 在通知寄出（關閉）之後：關閉後他自己登不進來，只可能是管理員動的（例如恢復後又封鎖）→ 不當久未登入
    // - modify_date 在排進佇列之後、他自己卻沒有再登入過（login_date 早於排進佇列）：也是管理員動的（例如排進佇列後、關閉前被封鎖）
    // 12/1 以前管理員的操作不寫 modify_date，分不出來（已知風險，見 review）。
    public static function closedByDormantCron(array $m, ?int $userId = null): bool
    {
        $queued = self::legacyTime($m['dormant_queued_at'] ?? null);
        $mailed = self::legacyTime($m['dormant_mailed_at'] ?? null);
        if ($queued === null || $mailed === null) {
            return false;
        }
        $modified = self::legacyTime($m['modify_date'] ?? null);
        if ($modified === null || $modified->lte($queued)) {
            return true;
        }
        if (self::isOwnWriteBack($userId, $modified)) {
            return true; // 本人在新版改暱稱回寫的，不是管理員（小布 2026-12-07 S8）
        }
        $login = self::legacyTime($m['login_date'] ?? null);

        return ! ($modified->gt($mailed) || $login === null || $login->lt($queued));
    }

    // 久未登入關閉的人要不要藏：新版有比舊站關閉時間新、或兩年內的登入，就不藏（那是他在新版登入過；舊站的 login_date 不會這麼新）
    public static function hideDormant(mixed $lastLoginAt, array $m): bool
    {
        if ($lastLoginAt === null) {
            return true;
        }
        $last = Carbon::parse($lastLoginAt, config('app.timezone'));
        $legacyLogin = self::legacyTime($m['login_date'] ?? null);
        if ($legacyLogin !== null && $last->lte($legacyLogin)) {
            return true;   // 這個時間是舊站搬來的，不是在新版登入（小雙 12/11：legacy:sync-activity 會先把舊站 login_date 寫進 last_login_at）
        }
        $closed = self::legacyTime($m['dormant_mailed_at'] ?? null);

        return ! ($last->gte(now()->subYears(2)) || ($closed !== null && $last->gt($closed)));
    }

    // 舊站 basic.login_date → users.last_login_at。舊站存台北時間字串（h2019 date_default_timezone_set('Asia/Taipei')），
    // 照台北時間解讀再換成 app.timezone（現在也是台北，換了也照樣對）。0000-00-00、格式不對就不動。
    // 新版已經有比較新的登入時間（公測期間在新版登入過）就不蓋。回傳有沒有改。
    public static function syncLastLogin(int $userId, array $m): bool
    {
        $at = self::legacyTime($m['login_date'] ?? null)?->setTimezone(config('app.timezone'));
        if ($at === null || $at->gt(now()->addHour())) {
            return false;   // 未來時間是壞值：寫進去之後真的登入都比不贏它，也永遠不會被當久未登入（小雙 12/11，同 legacy:sync-activity）
        }

        return DB::table('users')->where('id', $userId)
            ->where(fn ($w) => $w->whereNull('last_login_at')->orWhere('last_login_at', '<', $at->format('Y-m-d H:i:s')))
            ->update(['last_login_at' => $at->format('Y-m-d H:i:s')]) > 0;
    }
}
