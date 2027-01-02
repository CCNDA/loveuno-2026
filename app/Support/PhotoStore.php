<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

// 會員照片的讀／刪。兩種路徑：
// - 一般路徑：新版自己存的檔（avatars 磁碟）
// - legacy:<目錄>/<檔名>：舊站已經放在 R2 公開桶的原檔，新版直接用、不搬（熊叔叔 11/22 TG 選甲「直接用 R2 原檔」：
//   「之前就是為了新版才把照片都放去R2」）。只用公開網址讀，新版手上沒有那個桶的寫入權限；
//   公測期間舊站也還在用同一個檔，所以新版刪照片只刪紀錄、不刪檔。
final class PhotoStore
{
    public const LEGACY_PREFIX = 'legacy:';

    // 舊站照片可能在的目錄（get_loveuno_image_url 的 $type）
    private const LEGACY_DIRS = ['member_photo/image', 'diary_pic', 'member_photo/testi_pic'];

    private const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    // 做縮圖時原圖的像素上限。GD 解開一張圖大約要「寬×高×4」bytes，再加縮放時的另一份；記憶體用完是 fatal error，
    // try/catch 接不到，那張頭像會每次 500（小布 2026-12-02 審查），所以解碼前一定先看像素數。
    // 上限 2500 萬像素：涵蓋一般手機原圖（4284×5712＝2447 萬；12/2 上公測站時 2000 萬的上限把它擋在外面、15MB 照舊整張傳）。
    // 不放到 4000 萬：正式機只有 2GB 記憶體，再大的圖寧可給原圖，也不要冒把整站拖垮的風險（小布 2026-12-02 審查）。
    public const THUMB_MAX_PIXELS = 25_000_000;

    // 超過這個像素數算「大圖」：做縮圖的這一次請求暫時把 PHP 記憶體上限加大，而且同一時間只讓一張大圖解碼（檔案鎖）。
    // 拿不到鎖、或記憶體上限調不上去，就照舊給原圖、不寫快取，下次再試。縮圖做一次就存起來，之後讀檔不會再走到這裡。
    public const THUMB_BIG_PIXELS = 12_000_000;

    public const THUMB_BIG_MEMORY = '384M';

    // 測試用：換掉「調高記憶體上限」的做法（模擬被 php_admin_value 鎖住、調不上去）。平常是 null
    public static ?\Closure $raiseMemoryUsing = null;

    // 「舊站那張照片縮小後存成新站的檔」用的檔名：由舊站路徑算出來，固定不變（photos:localize-big、ImportLegacyExport 共用）。
    // 同步看到會員的照片是這個檔名，就知道它是同一張舊站照片縮小來的，不要蓋回去（2026-12-03）。
    public static function localizedName(string $legacyPath, string $prefix = ''): string
    {
        return $prefix . 'lg-' . sha1($legacyPath) . '.jpg';
    }

    public static function isLegacy(?string $path): bool
    {
        return is_string($path) && str_starts_with($path, self::LEGACY_PREFIX);
    }

    // 從舊站搬來的照片：直接用 R2 原檔的，或縮小後存成新站檔的（localizedName，沒有前綴的大頭照）
    public static function fromLegacy(?string $path): bool
    {
        return self::isLegacy($path) || (is_string($path) && preg_match('/^lg-[0-9a-f]{40}\.jpg$/', $path) === 1);
    }

    // 匯入用：組出 legacy: 路徑；目錄不在清單、檔名怪怪的就回 null
    public static function legacyRef(string $dir, string $file): ?string
    {
        $file = ltrim($file, '/');
        if (! in_array($dir, self::LEGACY_DIRS, true) || $file === '' || str_contains($file, '..') || ! preg_match('#^[^\x00-\x1f?\#\\\\]+$#u', $file)) {
            return null;
        }

        return self::LEGACY_PREFIX . $dir . '/' . $file;
    }

    // 讀出照片內容與 Content-Type；沒有、讀不到、不是圖片都回 null（呼叫端回 404）
    // 舊站照片（R2）單檔大小上限：超過就當作沒有這張，不整個讀進記憶體再傳出去（Asana 1220767466375779）。
    // 20MB：公測站實際有 15MB 多的手機原圖；php-fpm 記憶體上限 256M、同時 5 個行程，20MB 一張還撐得住。測試會改小。
    public static int $legacyMaxBytes = 20 * 1024 * 1024;

    public static function read(?string $path): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (! self::isLegacy($path)) {
            $disk = Storage::disk('avatars');

            return $disk->exists($path) ? ['bytes' => $disk->get($path), 'type' => 'image/jpeg'] : null;
        }
        $url = self::legacyUrl($path);
        if ($url === null) {
            return null;
        }
        $max = self::$legacyMaxBytes;
        $declared = 0; // on_headers 看到的 Content-Length（超過上限才記）
        try {
            // on_headers：一收到標頭、還沒開始收內容就看 Content-Length，太大直接中斷（丟例外 → 下面當作沒有這張）
            $res = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()
                ->withOptions(['on_headers' => static function ($r) use ($max, &$declared): void {
                    $len = (int) $r->getHeaderLine('Content-Length');
                    if ($len > $max) {
                        $declared = $len;
                        throw new \RuntimeException('legacy photo too large');
                    }
                }])->get($url);
        } catch (Throwable) {
            if ($declared > 0) {
                self::logTooLarge($path, $declared);
            }

            return null;
        }
        if (! $res->successful()) {
            return null;
        }
        if ((int) $res->header('Content-Length') > $max) {
            self::logTooLarge($path, (int) $res->header('Content-Length'));

            return null;
        }
        $bytes = $res->body();
        if (strlen($bytes) > $max) {
            // 沒有 Content-Length（分段傳輸）的：這裡已經整個讀進記憶體了，只擋得住「再傳出去」。R2 的 GET 都會帶 Content-Length，實際碰不到（小布 2026-12-03）
            self::logTooLarge($path, strlen($bytes));

            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info['mime'] ?? '', self::MIMES, true)) {
            return null;
        }

        return ['bytes' => $bytes, 'type' => $info['mime']];
    }

    // 頭像用的小圖（置中裁成正方形的 JPEG）。第一次做好存在本機 local 磁碟的 thumbs/，之後直接讀檔：
    // 舊站搬來的頭像是 R2 上的原始大圖（有 4MB 的），頭像最大只顯示 150px，每次整張抓下來再傳出去很慢（熊叔叔 2026-12-02「beta 載入有點慢」）。
    // 快取的檔名用「路徑＋尺寸」算：換照片路徑就變，不會拿到舊圖。做不出縮圖（格式怪、像素太多）就回原圖。
    // $crop = false：不裁切，長邊最多 $size（日記附圖用；AvatarImage::fit）。快取檔名另外算，不會跟正方形的混在一起。
    public static function thumb(?string $path, int $size = 320, bool $crop = true): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }
        $cache = self::thumbKey($path, $size, $crop);
        $disk = Storage::disk('local');
        try {
            if ($disk->exists($cache)) {
                // 常被看的不要被 thumbs:prune 當成舊的刪掉：修改時間早於 1 天才 touch 一次（每張每天最多多寫一次；小布 2026-12-03）
                if ($disk->lastModified($cache) < time() - 86400) {
                    @touch($disk->path($cache));
                }
                $bytes = $disk->get($cache);
                if (! self::thumbOnR2($cache)) {
                    self::pushThumb($cache, $bytes, $size, $crop, $path); // 改直接給 R2 網址以前做好的縮圖：有人看到就補推上去
                }

                return ['bytes' => $bytes, 'type' => 'image/jpeg'];
            }
        } catch (Throwable) {
            // 快取讀不到就當作沒有，往下重做
        }
        $img = self::read($path);
        if ($img === null) {
            return null;
        }
        // 只讀標頭取寬高（不解碼）：太大的不做縮圖，直接給原圖，也不寫快取
        $info = @getimagesizefromstring($img['bytes']);
        if (! $info || $info[0] * $info[1] > self::THUMB_MAX_PIXELS) {
            return $img;
        }
        $lock = null;
        if ($info[0] * $info[1] > self::THUMB_BIG_PIXELS) {
            $lock = self::bigImageLock();
            if ($lock === null) {
                return $img; // 已經有別的請求在解大圖：這一次給原圖，不排隊等
            }
            $raised = self::$raiseMemoryUsing ? (self::$raiseMemoryUsing)(self::THUMB_BIG_MEMORY) : self::raiseMemoryLimit(self::THUMB_BIG_MEMORY);
            if (! $raised) {
                self::releaseLock($lock);

                return $img; // 記憶體上限調不上去：不解碼（硬解會 fatal，那張就變 500）
            }
        }
        $jpeg = null;
        $tmp = tempnam(sys_get_temp_dir(), 'luth');
        if ($tmp !== false) {
            try {
                file_put_contents($tmp, $img['bytes']);
                $jpeg = $crop ? AvatarImage::fromUpload($tmp, $size, $size) : AvatarImage::fit($tmp, $size);
            } catch (Throwable) {
                $jpeg = null; // 做不出縮圖：照原本的給
            } finally {
                @unlink($tmp);
            }
        }
        self::releaseLock($lock);
        if ($jpeg === null) {
            return $img;
        }
        try {
            $disk->put($cache, $jpeg);
        } catch (Throwable) {
            // 存不了（磁碟滿、權限）不影響這一次回應
        }
        self::pushThumb($cache, $jpeg, $size, $crop, $path);
        self::forgetThumbsIfGone($path);

        return ['bytes' => $jpeg, 'type' => 'image/jpeg'];
    }

    // 縮圖的儲存路徑（本機 local 磁碟與 R2 avatars 磁碟用同一個）：由「原圖路徑＋尺寸」算，換照片就換路徑
    public static function thumbKey(string $path, int $size, bool $crop): string
    {
        $hash = sha1($path . '|' . $size . ($crop ? '' : '|fit'));

        return 'thumbs/' . substr($hash, 0, 2) . '/' . $hash . '.jpg';
    }

    // 這張縮圖推上 R2 了沒：看本機的記號檔（<key 去掉 .jpg>.r2）。畫頁面時每張頭像都要問，所以只看本機、不連 R2。
    // thumbs:prune 只刪 .jpg，記號檔留著：本機那份被刪了，R2 上的還在，照樣給 R2 網址
    public static function thumbOnR2(string $key): bool
    {
        return is_file(Storage::disk('local')->path(self::thumbMarker($key)));
    }

    // 縮圖的寬高 [寬, 高]；還不知道回 null。單篇日記頁要先知道照片是直的還是橫的，才排得出版面、頁面也不會先跳一下。
    // 直接讀本機那張縮圖的檔頭，不另外記一份：沒有第二份資料，就不會跟縮圖對不起來、也不會在照片刪掉以後留著。
    // 本機沒有縮圖（還沒做過、被 thumbs:prune 清掉）或剛好寫到一半：回 null，這一次走站內路由，做好縮圖下次就知道了。
    /** @return array{0:int,1:int}|null */
    public static function thumbSize(?string $path, int $size, bool $crop): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }
        try {
            $file = Storage::disk('local')->path(self::thumbKey($path, $size, $crop));
            $info = is_file($file) ? @getimagesize($file) : false; // 看完檔案還在、讀的時候剛好被刪：回 false
        } catch (Throwable) {
            return null;
        }

        return $info && $info[0] > 0 && $info[1] > 0 ? [$info[0], $info[1]] : null;
    }

    private static function thumbMarker(string $key): string
    {
        return substr($key, 0, -4) . '.r2';
    }

    // 推上 R2（avatars 私有桶）：回應送出以後才做（defer），不拖慢這一次；推成功才寫記號檔，推失敗下次再推。
    // 頭像小圖瀏覽器可以留 7 天（網址帶照片更新時間）；相簿格子、日記附圖照原本只留 1 小時（被退回或刪掉後別人的瀏覽器不要留太久）
    public static function pushThumb(string $key, string $jpeg, int $size, bool $crop, string $path): void
    {
        if (! PhotoUrl::signable()) {
            return;
        }
        $cache = ($crop && $size === 320) ? 'private, max-age=604800' : 'private, max-age=3600';
        defer(static function () use ($key, $jpeg, $cache, $path): void {
            self::pushThumbNow($key, $jpeg, $cache);
            self::forgetThumbsIfGone($path); // 推的這段時間照片被刪了：剛推上去的也要收掉
        });
    }

    // 做縮圖、推縮圖的途中照片剛好被會員刪掉：刪照片那邊已經清過縮圖，我們後寫的那張會留下來，所以寫完再看一次原圖還在不在。
    // 舊站搬來的（legacy:）原檔本來就不刪，改看有沒有「不再用」的紀錄、而且沒有人在用。查不到（R2 連不上）就先留著，不亂刪
    private static function forgetThumbsIfGone(string $path): void
    {
        try {
            $gone = self::isLegacy($path) ? self::legacyRemoved($path) : ! Storage::disk('avatars')->exists($path);
        } catch (Throwable) {
            return;
        }
        if ($gone) {
            self::forgetThumbs($path);
        }
    }

    private static function legacyRemoved(string $path): bool
    {
        if (! DB::table('legacy_photo_removals')->where('path', mb_substr($path, 0, 255))->exists()) {
            return false;
        }
        foreach (self::PHOTO_PATH_COLUMNS as [$table, $col]) {
            if (DB::table($table)->where($col, $path)->exists()) {
                return false;
            }
        }

        return true;
    }

    public static function pushThumbNow(string $key, string $jpeg, string $cacheControl = 'private, max-age=3600'): bool
    {
        try {
            if (! Storage::disk('avatars')->put($key, $jpeg, ['CacheControl' => $cacheControl, 'ContentType' => 'image/jpeg'])) {
                return false;
            }
            Storage::disk('local')->put(self::thumbMarker($key), '');

            return true;
        } catch (Throwable) {
            return false; // R2 連不上：下次有人看再推
        }
    }

    // 超過單檔上限被擋的舊站照片記一行，之後才知道是哪幾張（要不要另外縮小搬回）。只記儲存路徑與大小，不記完整網址。
    private static function logTooLarge(string $path, int $bytes): void
    {
        try {
            Log::warning('legacy photo over size limit', ['path' => $path, 'bytes' => $bytes, 'max' => self::$legacyMaxBytes]);
        } catch (Throwable) {
            // 記不了 log 不影響回應
        }
    }

    // 縮圖快取總量上限：超過就從最久沒動的開始刪到上限以下（thumbs:prune 每天跑）。刪掉的下次有人看會重做。
    // 回傳 [刪了幾個, 刪掉多少 bytes, 剩多少 bytes]。鎖檔（.big.lock）不算也不刪。
    /** @return array{0:int,1:int,2:int} */
    public static function pruneThumbs(int $maxBytes): array
    {
        $disk = Storage::disk('local');
        $files = [];
        $total = 0;
        foreach ($disk->allFiles('thumbs') as $f) {
            if (! str_ends_with($f, '.jpg')) {
                continue;
            }
            try {
                $size = $disk->size($f);
                $files[] = [$disk->lastModified($f), $size, $f];
                $total += $size;
            } catch (Throwable) {
                // 列的時候還在、讀的時候被別的行程刪掉：跳過
            }
        }
        usort($files, static fn ($a, $b) => $a[0] <=> $b[0] ?: strcmp($a[2], $b[2])); // 舊的在前
        $n = 0;
        $freed = 0;
        foreach ($files as [, $size, $f]) {
            if ($total <= $maxBytes) {
                break;
            }
            try {
                if ($disk->delete($f)) {
                    $total -= $size;
                    $freed += $size;
                    $n++;
                }
            } catch (Throwable) {
                // 刪不掉的留著，下一個
            }
        }

        return [$n, $freed, $total];
    }

    // 大圖解碼用的鎖：local 磁碟 thumbs/.big.lock。拿得到回檔案代號，拿不到（別人正在用）或開不了檔回 null。不等待。
    /** @return resource|null */
    private static function bigImageLock()
    {
        try {
            $disk = Storage::disk('local');
            $disk->makeDirectory('thumbs');
            $fh = @fopen($disk->path('thumbs/.big.lock'), 'c');
        } catch (Throwable) {
            return null;
        }
        if (! $fh) {
            return null;
        }
        if (! flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);

            return null;
        }

        return $fh;
    }

    /** @param resource|null $fh */
    private static function releaseLock($fh): void
    {
        if (is_resource($fh)) {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // 只往上調、不往下調（已經比較大、或是 -1 不限制就不動）；只影響這一次請求。
    // 回傳「現在的上限夠不夠」：調完讀回來確認，被 php-fpm 的 php_admin_value 鎖住調不上去就回 false。
    public static function raiseMemoryLimit(string $to): bool
    {
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1') {
                return PHP_INT_MAX;
            }
            $n = (int) $v;

            return match (strtoupper(substr($v, -1))) {
                'G' => $n * 1024 ** 3,
                'M' => $n * 1024 ** 2,
                'K' => $n * 1024,
                default => $n,
            };
        };
        if ($bytes((string) ini_get('memory_limit')) < $bytes($to)) {
            @ini_set('memory_limit', $to);
        }

        return $bytes((string) ini_get('memory_limit')) >= $bytes($to);
    }

    // 存一張新照片。存不進去（磁碟滿、R2 連不上）記到錯誤紀錄、回 false，呼叫端要跟會員說、舊照片不要動
    public static function save(string $path, string $jpeg): bool
    {
        try {
            return Storage::disk('avatars')->put($path, $jpeg) !== false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    // 刪檔：舊站的原檔不刪（舊站還在用），只刪新版自己存的。
    // 舊站的（legacy:）記到 legacy_photo_removals，正式切換、舊站下線後照表刪 R2 原檔（Asana 1220767329191271）。
    // $source：哪裡刪的（album／profile_photo_delete…）；$ownerId：照片是誰的
    public static function delete(?string $path, string $source = 'unknown', ?int $ownerId = null): void
    {
        if ($path === null || $path === '') {
            return;
        }
        if (self::isLegacy($path)) {
            self::recordLegacyRemoval($path, $source, $ownerId);
        } else {
            // 資料都是先改好才刪檔：刪不掉不能讓頁面 500，記下是哪個檔、從哪裡刪的，之後清。刪不掉有時丟例外、有時只回 false，兩種都算
            try {
                if (Storage::disk('avatars')->delete($path) === false) {
                    self::logDeleteFailed($path, $source, $ownerId, '儲存空間回覆刪除失敗');
                }
            } catch (Throwable $e) {
                self::logDeleteFailed($path, $source, $ownerId, get_class($e));
                report($e);
            }
        }
        // 舊站、新版的照片都要清 R2 縮圖（縮圖是新版做的）；合併 feat/photo-r2 時 git 把這行併進 recordLegacyRemoval，新版照片就漏清
        self::forgetThumbs($path);
    }

    // 要清的檔從 log 找「照片檔刪不掉」
    private static function logDeleteFailed(string $path, string $source, ?int $ownerId, string $why): void
    {
        try {
            Log::error('照片檔刪不掉，要再清', ['disk' => 'avatars', 'path' => $path, 'source' => $source, 'owner' => $ownerId, 'why' => $why]);
        } catch (Throwable) {
            error_log("照片檔刪不掉，要再清：avatars {$path}（{$source}，會員 {$ownerId}，{$why}）"); // 連 log 都寫不進去：寫到 PHP 的錯誤紀錄，頁面照常
        }
    }

    // 記一筆「新版不再用的舊站照片」；寫不進去只回報，不擋會員刪照片
    public static function recordLegacyRemoval(string $path, string $source, ?int $ownerId = null): void
    {
        if (! self::isLegacy($path)) {
            return;
        }
        try {
            $uid = auth()->id();
            \Illuminate\Support\Facades\DB::table('legacy_photo_removals')->insert([
                'path' => mb_substr($path, 0, 255),
                'source' => mb_substr($source, 0, 40),
                'owner_id' => $ownerId,
                'actor' => $uid ? 'user:' . $uid : (app()->runningInConsole() ? 'console' : 'guest'),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // 照片換掉／刪掉／退回時，連 R2 上的縮圖（和本機快取）一起刪（舊站的照片也是：縮圖是新版做的），之前發出去的網址就打不開了。
    // 三種尺寸：頭像 320、相簿 480、日記附圖 960（不裁）
    public const THUMB_VARIANTS = [[320, true], [480, true], [960, false]];

    public static function forgetThumbs(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }
        foreach (self::THUMB_VARIANTS as [$size, $crop]) {
            // 不看記號檔：記號檔可能遺失（換機、清快取），R2 上的縮圖照樣要刪
            $key = self::thumbKey($path, $size, $crop);
            try {
                Storage::disk('avatars')->delete($key);
                // 本機那張也刪：留著的話 thumbs:push-r2 可能又把它推上去（小布 12/24 審查）
                Storage::disk('local')->delete([self::thumbMarker($key), $key]);
            } catch (Throwable) {
                // 刪不掉：記號檔留著，網址照給（權限檢查已經擋住看不到的人）
            }
        }
    }

    // 現在還用得到的縮圖 key（小布 PR #18 審查第 5 點）：資料表裡每一張還在的照片路徑 × 三種尺寸。
    // 縮圖檔名是雜湊、反推不回原圖路徑，所以反過來從資料庫算「該有哪些」，不在這份名單裡的就是原圖已刪
    // （會員換照片／刪照片／退回／註銷清資料）留下來的孤兒。thumbs:push-r2 用它跳過孤兒。
    // 照片路徑出處：個人檔案大頭照與封面、相簿、日記附圖、見證（見證目前沒做縮圖，列進來只是保險）
    public const PHOTO_PATH_COLUMNS = [
        ['profiles', 'photo_path'],
        ['profiles', 'photo_review_path'],
        ['profiles', 'cover_path'],
        ['album_photos', 'path'],
        ['diaries', 'image_path'],
        ['love_stories', 'photo_path'],
    ];

    // 名單只存 sha1 的 20 bytes（不存整個 key 字串），十萬列照片 × 3 種尺寸也只佔二十幾 MB（小布 12/24 審查）。
    // 查某個 key 在不在名單裡用 isLiveThumb()
    /** @return array<string, true> */
    public static function liveThumbKeys(): array
    {
        $keys = [];
        foreach (self::PHOTO_PATH_COLUMNS as [$table, $col]) {
            foreach (DB::table($table)->whereNotNull($col)->where($col, "!=", "")->select($col)->cursor() as $row) {
                foreach (self::THUMB_VARIANTS as [$size, $crop]) {
                    $keys[(string) self::thumbHash(self::thumbKey((string) $row->{$col}, $size, $crop))] = true;
                }
            }
        }

        return $keys;
    }

    /** @param array<string, true> $live */
    public static function isLiveThumb(array $live, string $key): bool
    {
        $h = self::thumbHash($key);

        return $h !== null && isset($live[$h]);
    }

    // thumbs/ab/<40 位 sha1>.jpg → 20 bytes；不是這個形狀就回 null（當成不在名單裡）
    private static function thumbHash(string $key): ?string
    {
        return preg_match('#^thumbs/[0-9a-f]{2}/([0-9a-f]{40})\.jpg$#', $key, $m) ? hex2bin($m[1]) : null;
    }

    // 舊站照片的公開網址（PhotoUrl 直接給瀏覽器用）
    public static function legacyPublicUrl(string $path): ?string
    {
        return self::isLegacy($path) ? self::legacyUrl($path) : null;
    }

    private static function legacyUrl(string $path): ?string
    {
        $base = rtrim((string) config('loveuno.legacy_photo_url'), '/');
        $rest = substr($path, strlen(self::LEGACY_PREFIX));
        foreach (self::LEGACY_DIRS as $dir) {
            if (str_starts_with($rest, $dir . '/')) {
                $ref = self::legacyRef($dir, substr($rest, strlen($dir) + 1));
                if ($base === '' || $ref === null || ! str_starts_with($base, 'https://')) {
                    return null;
                }

                return $base . '/' . $dir . '/' . str_replace('%2F', '/', rawurlencode(substr($rest, strlen($dir) + 1)));
            }
        }

        return null;
    }
}
