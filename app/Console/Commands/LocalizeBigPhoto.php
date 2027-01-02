<?php

namespace App\Console\Commands;

use App\Support\AvatarImage;
use App\Support\PhotoStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// 把「舊站搬來、檔案太大」的照片換成新站自己的縮小檔（熊叔叔 2026-12-03 TG 按鈕選丙；Asana 1220767466375779）。
// 緣由：舊站照片單檔上限 20MB 上線後，超過的 12 張（相簿 9、頭像 3，最大 39.7MB）會從畫面消失；把上限調高又會讓
//       這種做不出縮圖的大圖每次整張傳出去。所以把它們縮小存成新站的檔，資料改指向新檔；R2 上的原檔不動。
// 分兩步（小布 12/3：縮小不要在正式機做，40MB 的 JPEG 解開要 200～400MB 記憶體）：
//   1. 在開發機：photos:localize-big shrink <原檔> <輸出檔> --max=1200   → 轉正、清 EXIF、等比例縮小成 JPEG
//   2. 在正式機：photos:localize-big apply <avatar|album|diary> <id> <縮好的檔> [--dry-run]
//      還原：    photos:localize-big revert <avatar|album|diary> <id>
// apply 會把「原本的路徑」記在 local 磁碟 localized-photos.jsonl；revert 靠它改回去。只印種類、id、大小，不印網址與個資。
class LocalizeBigPhoto extends Command
{
    protected $signature = 'photos:localize-big {action : shrink／apply／revert} {a? : shrink=原檔；apply／revert=種類} {b? : shrink=輸出檔；apply／revert=id}
        {c? : apply=縮好的檔} {--max=1200 : shrink 的長邊上限} {--dry-run : apply 只檢查不寫}';

    protected $description = '舊站搬來的超大照片：縮小（開發機）、換成新站的檔（正式機）、還原';

    private const KINDS = [
        'avatar' => ['table' => 'profiles', 'key' => 'user_id', 'col' => 'photo_path', 'prefix' => '', 'touch' => 'photo_updated_at'],
        'album' => ['table' => 'album_photos', 'key' => 'id', 'col' => 'path', 'prefix' => 'album/', 'touch' => null],
        'diary' => ['table' => 'diaries', 'key' => 'id', 'col' => 'image_path', 'prefix' => 'diary/', 'touch' => 'image_updated_at'],
    ];

    private const LOG = 'localized-photos.jsonl';

    private const MAX_OUT_BYTES = 5 * 1024 * 1024; // 縮好的檔最多 5MB：超過代表沒縮到

    // shrink 的像素上限：1.5 億（網站上傳是 4,000 萬）。只在開發機手動跑、記憶體先調到 2G；測試站演練時 4,800 萬像素的圖被原本的上限擋下
    private const SHRINK_MAX_PIXELS = 150_000_000;

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'shrink' => $this->shrink(),
            'apply' => $this->apply(),
            'revert' => $this->revert(),
            default => $this->fail2('第一個參數要是 shrink、apply 或 revert。'),
        };
    }

    private function fail2(string $msg): int
    {
        $this->error($msg);

        return 1;
    }

    // 開發機用：原檔 → 轉正、清 EXIF、長邊最多 --max 的 JPEG
    private function shrink(): int
    {
        [$in, $out, $max] = [(string) $this->argument('a'), (string) $this->argument('b'), (int) $this->option('max')];
        if (! is_file($in) || $out === '' || $max < 200 || $max > 4096) {
            return $this->fail2('用法：photos:localize-big shrink <原檔> <輸出檔> --max=1200（200～4096）');
        }
        PhotoStore::raiseMemoryLimit('2048M'); // 4,000 萬像素以上的 JPEG 解開要幾百 MB；所以只在開發機跑
        try {
            $jpeg = AvatarImage::fit($in, $max, self::SHRINK_MAX_PIXELS);
        } catch (\Throwable $e) {
            return $this->fail2('縮不了：' . $e->getMessage());
        }
        file_put_contents($out, $jpeg);
        $info = getimagesizefromstring($jpeg);
        $this->info(sprintf('縮好了：%d×%d、%.1f KB（原檔 %.1f MB）', $info[0], $info[1], strlen($jpeg) / 1024, filesize($in) / 1048576));

        return 0;
    }

    private function target(): ?array
    {
        $kind = (string) $this->argument('a');
        $id = (int) $this->argument('b');
        if (! isset(self::KINDS[$kind]) || $id < 1) {
            $this->error('種類要是 avatar、album 或 diary，id 要是正整數。');

            return null;
        }
        $k = self::KINDS[$kind];
        if ($kind === 'avatar') { // 舊站那張還在等審的，放在送審欄位
            $p = DB::table('profiles')->where('user_id', $id)->first(['photo_path', 'photo_review_path']);
            if ($p && ! PhotoStore::fromLegacy($p->photo_path) && PhotoStore::fromLegacy($p->photo_review_path)) {
                $k = ['col' => 'photo_review_path', 'touch' => 'photo_review_at'] + $k;
            }
        }
        $row = DB::table($k['table'])->where($k['key'], $id)->first([$k['key'], $k['col']]);
        if ($row === null) {
            $this->error("找不到 {$kind} #{$id}。");

            return null;
        }

        return [$kind, $id, $k, (string) $row->{$k['col']}];
    }

    private function apply(): int
    {
        if (! $t = $this->target()) {
            return 1;
        }
        [$kind, $id, $k, $old] = $t;
        $file = (string) $this->argument('c');
        if (! PhotoStore::isLegacy($old)) {
            return $this->fail2("{$kind} #{$id} 現在不是舊站照片（可能已經換過了），沒有動。");
        }
        if (! is_file($file)) {
            return $this->fail2('找不到縮好的檔。');
        }
        $bytes = (string) file_get_contents($file);
        $info = @getimagesizefromstring($bytes);
        if (! $info || ($info['mime'] ?? '') !== 'image/jpeg' || strlen($bytes) > self::MAX_OUT_BYTES || max($info[0], $info[1]) > 4096) {
            return $this->fail2('縮好的檔要是 JPEG、5MB 以下、長邊 4096 以下。沒有動。');
        }
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            if (is_array($exif) && (isset($exif['GPSLatitude']) || isset($exif['GPSLongitude']))) {
                return $this->fail2('這個檔還帶著拍攝位置（GPS），請用 shrink 重做。沒有動。');
            }
        }
        $new = PhotoStore::localizedName($old, $k['prefix']);
        $this->line(sprintf('%s #%d：舊站照片 → %s（%d×%d、%.1f KB）', $kind, $id, $new, $info[0], $info[1], strlen($bytes) / 1024));
        if ($this->option('dry-run')) {
            $this->info('（--dry-run：沒有寫入）');

            return 0;
        }
        // 先記原值（還原用），再放檔，最後才改資料；任何一步失敗前面的都留得下來、資料還沒動
        Storage::disk('local')->append(self::LOG, json_encode(['at' => now()->toIso8601String(), 'kind' => $kind, 'id' => $id, 'old' => $old, 'new' => $new], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! Storage::disk('avatars')->put($new, $bytes)) {
            return $this->fail2('檔案沒有存成功，資料沒有動。');
        }
        $set = [$k['col'] => $new] + ($k['touch'] ? [$k['touch'] => now()] : []);
        $n = DB::table($k['table'])->where($k['key'], $id)->where($k['col'], $old)->update($set);
        if ($n !== 1) {
            return $this->fail2('資料那一列剛好被別人改了（更新 0 列）。檔案已放好但資料沒有動，請重查。');
        }
        $back = PhotoStore::read($new);
        if ($back === null || strlen($back['bytes']) !== strlen($bytes)) {
            return $this->fail2('回讀不到剛放的檔！請馬上 revert。');
        }
        $this->info('換好了，回讀大小相符。還原：photos:localize-big revert ' . $kind . ' ' . $id);

        return 0;
    }

    private function revert(): int
    {
        if (! $t = $this->target()) {
            return 1;
        }
        [$kind, $id, $k, $cur] = $t;
        $disk = Storage::disk('local');
        $entry = null;
        foreach ($disk->exists(self::LOG) ? explode("\n", (string) $disk->get(self::LOG)) : [] as $line) {
            $j = json_decode($line, true);
            if (is_array($j) && ($j['kind'] ?? '') === $kind && (int) ($j['id'] ?? 0) === $id) {
                $entry = $j; // 取最後一筆
            }
        }
        if ($entry === null) {
            return $this->fail2("紀錄裡沒有 {$kind} #{$id}，沒有動。");
        }
        if ($cur !== $entry['new']) {
            return $this->fail2("{$kind} #{$id} 現在的檔不是當時換上去的那一個（可能會員自己換過照片了），沒有動。");
        }
        $set = [$k['col'] => $entry['old']] + ($k['touch'] ? [$k['touch'] => now()] : []);
        $n = DB::table($k['table'])->where($k['key'], $id)->where($k['col'], $cur)->update($set);
        if ($n !== 1) {
            // 那一列剛好被別人改了：資料沒改回去，新檔就不能刪（刪了會變破圖；小布 2026-12-03）
            return $this->fail2("{$kind} #{$id} 的資料沒有改到（更新 {$n} 列），新站那個檔沒有刪，請重查。");
        }
        Storage::disk('avatars')->delete($cur);
        $this->info("{$kind} #{$id} 改回舊站照片了，新站那個檔已刪。");

        return 0;
    }
}
