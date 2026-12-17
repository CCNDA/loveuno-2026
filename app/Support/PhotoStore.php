<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        $hash = sha1($path . '|' . $size . ($crop ? '' : '|fit'));
        $cache = 'thumbs/' . substr($hash, 0, 2) . '/' . $hash . '.jpg';
        $disk = Storage::disk('local');
        try {
            if ($disk->exists($cache)) {
                // 常被看的不要被 thumbs:prune 當成舊的刪掉：修改時間早於 1 天才 touch 一次（每張每天最多多寫一次；小布 2026-12-03）
                if ($disk->lastModified($cache) < time() - 86400) {
                    @touch($disk->path($cache));
                }

                return ['bytes' => $disk->get($cache), 'type' => 'image/jpeg'];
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

        return ['bytes' => $jpeg, 'type' => 'image/jpeg'];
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

            return;
        }
        Storage::disk('avatars')->delete($path);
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
