<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

// 把上傳的照片重新做成 JPEG（大頭照 600×600、封面 1200×400 裁切；日記附圖 fit() 只縮不裁）：
// - 用 GD 重新編碼，原檔裡的 EXIF（拍攝地點、相機資訊）全部丟掉，也順便擋掉藏在圖片裡的其他內容
// - 先照 EXIF 的方向轉正；大頭照、封面再照目標比例裁切（大頭照以臉為中心，見 fromUploadWithFace）
class AvatarImage
{
    public const SIZE = 600;

    // 解開成點陣要「寬×高×4」bytes：4000 萬像素約 160MB，再大就可能把 PHP 記憶體吃光（decompression bomb）
    public const MAX_PIXELS = 40_000_000;

    // 直式照片找不到臉時，裁切中心放在由上往下 30%（跟愛的見證的預設一樣）
    private const PORTRAIT_FOCUS_Y = 30;

    // $w×$h：大頭照 600×600、封面 1200×400；照目標比例置中裁切再縮放
    public static function fromUpload(string $path, int $w = self::SIZE, int $h = self::SIZE): string
    {
        return self::crop(self::load($path), $w, $h, [50, 50]);
    }

    // 從原圖裡挑出跟目標同比例、最大的一塊，$focus（寬、高的 0～100）盡量放在中間，超出邊就貼邊
    private static function crop(\GdImage $src, int $w, int $h, array $focus): string
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $cw = $sw;
        $ch = (int) round($sw * $h / $w);
        if ($ch > $sh) {
            $ch = $sh;
            $cw = (int) round($sh * $w / $h);
        }
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // PNG 透明的地方填白
        imagecopyresampled($dst, $src, 0, 0, self::offset($sw, $cw, $focus[0]), self::offset($sh, $ch, $focus[1]), $w, $h, $cw, $ch);

        return self::jpeg($dst);
    }

    // 會員上傳的大頭照：先找臉，以臉為中心裁（熊叔叔 2027-01-01「應該要能自動對焦到臉部」；原本固定置中，直式全身照的頭會被切掉）。
    // 找不到臉、主機沒裝找臉程式、逾時：直式的裁上面一點（頭通常在上面），橫式的照舊置中。
    public static function fromUploadWithFace(string $path, int $w = self::SIZE, int $h = self::SIZE): string
    {
        $src = self::load($path);
        $focus = self::faceFocus($src);

        return self::crop($src, $w, $h, $focus ?? [50, imagesy($src) > imagesx($src) ? self::PORTRAIT_FOCUS_Y : 50]);
    }

    // 臉在哪裡（寬、高的 0～100）；找不到、或任何一步失敗都回 null，上傳照預設位置裁、不可以因為找臉而失敗
    // （暫存空間滿、暫存資料夾不能寫時 PHP 會發警告，Laravel 會把警告變成例外，所以整段包起來；小鹿 2027-01-01 審查）
    private static function faceFocus(\GdImage $src): ?array
    {
        if (! FaceFocus::available()) {
            return null;
        }
        $tmp = null;
        try {
            // 找臉用「轉正、縮小」之後的圖：手機直拍的原檔常是躺著的，拿原檔找會找不到或位置不對
            $jpeg = self::jpeg(self::shrink($src, 960));
            $tmp = self::faceTempFile();
            if (@file_put_contents($tmp, $jpeg) !== strlen($jpeg)) {
                throw new RuntimeException('暫存檔寫不進去');
            }

            return FaceFocus::find($tmp);
        } catch (Throwable $e) {
            self::warn('大頭照找臉沒做成，照預設位置裁：' . $e->getMessage());

            return null;
        } finally {
            if ($tmp !== null) {
                self::removeFaceTemp($tmp);
            }
        }
    }

    // 找臉用的暫存檔。這是會員還沒裁切的照片，所以放程式自己的私有資料夾（不放系統共用的 /tmp），資料夾和檔案都只有網站帳號能讀。
    // 不用 tempnam()：資料夾不能寫時它會改放到 /tmp。建之前先清掉一小時以上的舊檔（程式中途被中斷留下的）。小鹿 2027-01-01 審查
    private static function faceTempFile(): string
    {
        $dir = (string) config('loveuno.face.tmp');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('暫存資料夾建不起來');
        }
        @chmod($dir, 0700);
        foreach (glob($dir . '/face-*') ?: [] as $old) {
            if ((@filemtime($old) ?: PHP_INT_MAX) < time() - 3600) {
                self::removeFaceTemp($old);
            }
        }
        $file = $dir . '/face-' . bin2hex(random_bytes(12)) . '.jpg';
        $fh = @fopen($file, 'x');
        if (! $fh) {
            throw new RuntimeException('暫存檔建不起來');
        }
        fclose($fh);
        @chmod($file, 0600);

        return $file;
    }

    // 刪完要看有沒有真的刪掉：刪不掉就記一行（只記檔名），不影響上傳
    private static function removeFaceTemp(string $file): void
    {
        @unlink($file);
        clearstatcache(true, $file);
        if (file_exists($file)) {
            self::warn('找臉用的暫存照片刪不掉：' . basename($file));
        }
    }

    private static function warn(string $message): void
    {
        try {
            Log::warning($message);
        } catch (Throwable) {
            // 記不了 log 也不影響上傳
        }
    }

    // 日記附圖：不裁切，長邊超過 $max 才等比例縮小（設計稿日記卡片的大圖）
    // $maxPixels：像素上限，預設跟上傳一樣（MAX_PIXELS）。只有開發機手動縮超大舊照片（photos:localize-big shrink）會另外給大一點的。
    public static function fit(string $path, int $max = 1200, ?int $maxPixels = null): string
    {
        return self::jpeg(self::shrink(self::load($path, $maxPixels ?? self::MAX_PIXELS), $max));
    }

    private static function offset(int $full, int $part, int $percent): int
    {
        return max(0, min($full - $part, (int) round($full * $percent / 100 - $part / 2)));
    }

    private static function shrink(\GdImage $src, int $max): \GdImage
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = min(1, $max / max($sw, $sh));
        $w = max(1, (int) round($sw * $scale));
        $h = max(1, (int) round($sh * $scale));
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // PNG 透明的地方填白
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $sw, $sh);

        return $dst;
    }

    // 檢查格式與像素數、讀成 GD 圖、照 EXIF 方向轉正
    private static function load(string $path, int $maxPixels = self::MAX_PIXELS): \GdImage
    {
        $info = @getimagesize($path);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('不是支援的圖片格式');
        }
        if ($info[0] * $info[1] > $maxPixels) {
            throw new RuntimeException('圖片像素太多');
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if (! $src) {
            throw new RuntimeException('圖片讀不出來');
        }

        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            // EXIF 方向 1～8：2、4、5、7 是鏡像，要先翻再轉
            $o = (int) ($exif['Orientation'] ?? 1);
            if (in_array($o, [2, 4, 5, 7], true)) {
                imageflip($src, IMG_FLIP_HORIZONTAL);
            }
            $src = match ($o) {
                3, 4 => imagerotate($src, 180, 0),
                5, 6 => imagerotate($src, -90, 0),
                7, 8 => imagerotate($src, 90, 0),
                default => $src,
            };
        }

        return $src;
    }

    private static function jpeg(\GdImage $img): string
    {
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }
}
