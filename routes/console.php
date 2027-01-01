<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 手機認證到期（舊站 bin/expire_phone_certification.php 也是每天 03:20）
Schedule::command('phone:expire')->dailyAt('03:20');

// 名錄的教會清單（熊叔叔 11/6 決定 #11 甲：名錄每天匯出、愛諾園每天抓一次）；名錄大約晚上更新，清晨抓
Schedule::command('directory:sync-churches')->dailyAt('04:10');

// 公測寫入紀錄只留 BETA_AUDIT_KEEP_DAYS 天（預設 60；裡面有 email、手機這類個資。小布 11/21 審查 🟡6）
Artisan::command('beta:prune-audits', function () {
    $days = max(1, (int) config('loveuno.beta_audit_keep_days'));
    $n = \Illuminate\Support\Facades\DB::table('beta_audits')->where('created_at', '<', now()->subDays($days))->delete();
    $this->info("刪掉 {$n} 筆超過 {$days} 天的公測寫入紀錄");
})->purpose('公測寫入紀錄 beta_audits 只留 N 天');
Schedule::command('beta:prune-audits')->dailyAt('03:40');

// 簡訊寄送紀錄（sms_sends：簡訊編號、回應代碼，沒有號碼）只留 Sms::KEEP_DAYS 天
Artisan::command('sms:prune-sends', function () {
    $days = \App\Support\Sms::KEEP_DAYS;
    $n = \Illuminate\Support\Facades\DB::table('sms_sends')->where('created_at', '<', now()->subDays($days))->delete();
    $this->info("刪掉 {$n} 筆超過 {$days} 天的簡訊寄送紀錄");
})->purpose('簡訊寄送紀錄只留 N 天');
Schedule::command('sms:prune-sends')->dailyAt('03:45');

// 日記／代禱的草稿只留當天（熊叔叔 2026-12-01「但都是維持當天」）：過了半夜把昨天以前的清掉。
// 就算這支沒跑，寫日記頁也只會帶出今天存的（DiaryDraft::today）。
Artisan::command('diaries:purge-drafts', function () {
    $n = \App\Models\DiaryDraft::query()->stale()->delete();
    $this->info("刪掉 {$n} 份昨天以前的日記草稿");
})->purpose('日記／代禱草稿只留當天');
Schedule::command('diaries:purge-drafts')->dailyAt('00:05');

// 日記阿們通知（diary_amen_notices）只留 DiaryNotify::AMEN_KEEP_DAYS 天（小布 12/12 審查提醒 3：沒清理表會一直長）。
// 通知鈴只看 14 天；留久一點是為了「同一個人在同一篇按過、取消、又按不再通知」，超過保留天數再按會再通知一次。
Artisan::command('diaries:prune-amen-notices', function () {
    $days = \App\Support\DiaryNotify::AMEN_KEEP_DAYS;
    $n = \App\Models\DiaryAmenNotice::where('updated_at', '<', now()->subDays($days))->delete();
    $this->info("刪掉 {$n} 筆超過 {$days} 天的日記阿們通知");
})->purpose('日記阿們通知只留 N 天');
Schedule::command('diaries:prune-amen-notices')->dailyAt('03:50');

// 縮圖快取（storage/app/thumbs）上限：每天砍到 LOVEUNO_THUMB_CACHE_MB（預設 500）以下，舊的先刪，刪掉的下次有人看會重做。
// 小布 2026-12-03 複測提醒：日記附圖 7,490 張估 0.7～1.5GB，vm10 磁碟只剩 6.9G（Asana 1220767466375779）。
Artisan::command('thumbs:prune {--max-mb= : 上限（MB），不給就用設定值}', function () {
    $mb = (int) ($this->option('max-mb') ?? config('loveuno.thumb_cache_mb', 500));
    if ($mb < 1) {
        $this->error('上限至少 1MB。');

        return 1;
    }
    [$n, $freed, $left] = \App\Support\PhotoStore::pruneThumbs($mb * 1024 * 1024);
    $this->info(sprintf('縮圖快取：刪 %d 個（%.1f MB），剩 %.1f MB，上限 %d MB。', $n, $freed / 1048576, $left / 1048576, $mb));

    return 0;
})->purpose('縮圖快取超過上限就從舊的開始刪');
Schedule::command('thumbs:prune')->dailyAt('03:50');

// 本機已經做好的縮圖補推上 R2（照片直接給 R2 網址以前做的；12/15 會議三-11）。推過的有記號檔，重跑只推沒推過的。
// 頭像小圖（320×320）瀏覽器留 7 天，其他（相簿格子、日記附圖）1 小時，跟 PhotoStore::pushThumb 一樣
Artisan::command('thumbs:push-r2 {--limit=0 : 最多推幾張，0＝全部} {--list-orphans : 列出已經推上 R2、但原圖已刪的縮圖 key（只列不刪）}', function () {
    if (! \App\Support\PhotoUrl::signable()) { $this->error('avatars 磁碟不是 s3（或 LOVEUNO_PHOTO_DIRECT=false），不用推。'); return 1; }
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    $limit = (int) $this->option('limit');
    // 原圖已刪的縮圖不推（小布 PR #18 審查第 5 點）：先從資料庫算出還用得到的縮圖 key，不在名單裡的就是孤兒
    $startedAt = time();
    $live = \App\Support\PhotoStore::liveThumbKeys();
    [$pushed, $failed, $skipped, $orphans, $gone, $pushedOrphans, $pushedKeys] = [0, 0, 0, 0, 0, [], []];
    foreach ($disk->allFiles('thumbs') as $f) {
        if (str_ends_with($f, '.r2')) {
            $key = substr($f, 0, -3) . '.jpg';
            if (! \App\Support\PhotoStore::isLiveThumb($live, $key)) $pushedOrphans[] = $key; // 之前推上去、原圖後來刪了：只列不刪（R2 正式桶的刪除另外決定）
            continue;
        }
        if (! str_ends_with($f, '.jpg')) continue;
        // 檔案可能在列完之後被刪（03:50 thumbs:prune 同時在跑）：讀不到就跳過這張
        try {
            if (! \App\Support\PhotoStore::isLiveThumb($live, $f)) {
                // 本機這張是孤兒：不推；本機快取順便刪（剛做好的不動，免得刪到算名單之後才上傳的新照片）
                $orphans++;
                if ($disk->lastModified($f) < $startedAt) $disk->delete($f);
                continue;
            }
            if (\App\Support\PhotoStore::thumbOnR2($f)) { $skipped++; continue; }
            $bytes = (string) $disk->get($f);
        } catch (\Throwable) {
            $gone++;
            continue;
        }
        if ($bytes === '') { $gone++; continue; } // 空檔（被刪到一半、寫到一半）不推
        $info = @getimagesizefromstring($bytes);
        $cache = ($info && $info[0] === 320 && $info[1] === 320) ? 'private, max-age=604800' : 'private, max-age=3600';
        if (\App\Support\PhotoStore::pushThumbNow($f, $bytes, $cache)) { $pushed++; $pushedKeys[] = $f; } else { $failed++; }
        if ($limit > 0 && $pushed + $failed >= $limit) break;
    }
    // 算完名單到推完之間，原圖被刪（PhotoStore::delete 先刪了 R2，這裡又推上去、記號檔也寫回去）：
    // 推完再算一次名單，這一輪推的裡面已經不在名單的，照 forgetThumbs 收回（R2 那張＋記號檔）（小布 12/24 審查）
    unset($live); // 第一份名單用完了，先放掉再算第二份，峰值記憶體減半（小雙 12/24 審查建議）
    $recalled = 0;
    if ($pushedKeys !== []) {
        $liveNow = \App\Support\PhotoStore::liveThumbKeys();
        foreach ($pushedKeys as $k) {
            if (\App\Support\PhotoStore::isLiveThumb($liveNow, $k)) continue;
            try {
                \Illuminate\Support\Facades\Storage::disk('avatars')->delete($k);
                $disk->delete([substr($k, 0, -4) . '.r2', $k]);
                $recalled++;
            } catch (\Throwable) {
                $failed++;
            }
        }
    }
    $this->info("縮圖推上 R2：推 {$pushed} 張、失敗 {$failed} 張、之前推過 {$skipped} 張；原圖已刪不推 {$orphans} 張。"
        . ($recalled > 0 ? "推完原圖才被刪、已收回 {$recalled} 張。" : '')
        . ($gone > 0 ? "讀不到或空檔跳過 {$gone} 張。" : ''));
    $n = count($pushedOrphans);
    if ($n > 0) {
        $this->line("R2 上原圖已刪的舊縮圖 {$n} 張（只列不刪" . ($this->option('list-orphans') ? '' : '，加 --list-orphans 看 key') . '）');
        if ($this->option('list-orphans')) foreach ($pushedOrphans as $k) $this->line($k);
    }
    return $failed > 0 ? 1 : 0;
})->purpose('本機縮圖補推上 R2');

// 久未登入三段（App\Console\Commands\InactiveStages）：設定沒開（LOVEUNO_INACTIVE_STAGES_ENABLED）就什麼都不做。時間照舊站 check_login_status 04:30
// withoutOverlapping：前一天那次還沒跑完（例如寄信很慢）就不再開第二支（小鹿 12/20 跨模型審查）；真的同時跑，apply() 的條件 UPDATE 也只讓一支寄
Schedule::command('members:inactive-stages')->dailyAt('04:30')->withoutOverlapping(120);

// 愛諾園現況統計（熊叔叔 2026-12-20；Asana 1221684498503589）：整套查詢約 15 秒，每天算一次存檔，前台 /stats、後台 /admin/stats 只讀檔。
// 05:20：在舊站全量同步（台北 03:37）之後
Artisan::command('stats:snapshot {--public : 連前台 /stats 那份一起換（每月最後一天的排程用）}', function () {
    $public = (bool) $this->option('public');
    $run = function () use ($public): int {
        // 拿到鎖才看日期：23:5x 在等，等到過了半夜就不可以把隔天的數字當月底的公開
        if ($public && ! now()->isLastOfMonth()) {
            $this->error('前台那份只在每月最後一天換，今天不是，所以沒有動。');

            return 1;
        }
        // 先看上個月底那次有沒有發布（23:50 剛好主機重開就會漏），漏了用月底當天留的數字補發
        $failed = false;
        try {
            $missed = $public ? null : \App\Services\SiteStats::publishMissed();
        } catch (\RuntimeException $e) { // 補發寫不進去：後台那份還是要試著更新
            [$missed, $failed] = [null, true];
            $this->error('補發前台統計失敗：' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error('stats:snapshot 補發前台統計失敗', ['error' => $e->getMessage()]);
        }
        if ($missed === true) {
            $this->warn('前台那份上個月底沒有換到，已經用月底當天的數字補發。');
            \Illuminate\Support\Facades\Log::warning('stats:snapshot 補發了上個月底的前台統計');
        } elseif ($missed === false) {
            $this->error('前台那份不是上個月底的，也沒有月底的數字可以補。前台維持原樣，請人工處理。');
            \Illuminate\Support\Facades\Log::error('stats:snapshot 前台統計漏了上個月底，而且沒有月底的數字可以補');
        }
        try {
            $s = \App\Services\SiteStats::snapshot($public);
        } catch (\RuntimeException $e) {
            $this->error('現況統計沒有存好：' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error('stats:snapshot 沒有存好', ['error' => $e->getMessage()]);

            return 1;
        }
        $this->info('現況統計已更新：活躍交友會員 ' . $s['members']['total'] . ' 人');

        return $failed || $missed === false ? 1 : 0;
    };
    // 每天那支和月底那支共用一把鎖：手動跑剛好碰上排程，後來的等前一支做完
    try {
        return \App\Services\SiteStats::locked($run);
    } catch (\RuntimeException $e) {
        $this->error('現況統計沒有跑：' . $e->getMessage());
        \Illuminate\Support\Facades\Log::error('stats:snapshot 沒有跑', ['error' => $e->getMessage()]);

        return 1;
    }
})->purpose('算一次愛諾園現況統計（前台 /stats、後台 /admin/stats 用）');
Schedule::command('stats:snapshot')->dailyAt('05:20')->withoutOverlapping(30);
// 前台 /stats 每月最後一天換一次（熊叔叔 2027-01-01）：23:50 算，整天的資料都算進去
Schedule::command('stats:snapshot --public')->lastDayOfMonth('23:50')->withoutOverlapping(30);
