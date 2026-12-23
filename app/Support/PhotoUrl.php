<?php

namespace App\Support;

use App\Models\AlbumPhoto;
use App\Models\Diary;
use App\Models\LoveStory;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Throwable;

// 頁面上的照片網址：看得到的人直接給 R2 網址，瀏覽器自己去 R2 拿，不經 vm10 的 PHP
// （12/15 台灣聖經網改版會議三-11「送禮物慢」；熊叔叔 12/15 TG 選乙「照片改直接給 R2 網址（減輕主機負擔）」）。
// 權限檢查跟各控制器（PhotoController／AlbumController／DiaryInteractionController／LoveStoryController）用同一個方法：
// 檢查不過、或這張還沒有 R2 網址（縮圖還沒做好、沒有設定），就照舊給站內路由——路由會再檢查一次、做縮圖、推上 R2。
// - 舊站搬來的原圖（legacy:）：本來就在舊站的 R2 公開桶，給公開網址（舊站自己也是這樣給）
// - 新版存的原圖（avatars 磁碟是 s3）與縮圖：私有桶的預簽網址。起算時間對齊到 UTC 當天 0 點、2 天有效：
//   同一天網址不變，瀏覽器快取才留得住；最晚的那一刻也還有 1 天效期
// 關掉：.env 設 LOVEUNO_PHOTO_DIRECT=false，全部回到站內路由（跟改之前一樣）
final class PhotoUrl
{
    // 測試用：換掉預簽（測試的 avatars 磁碟是 fake，簽不了）。平常是 null
    public static ?\Closure $signUsing = null;

    public static function enabled(): bool
    {
        return (bool) config('loveuno.photo_direct', true);
    }

    // 私有桶（avatars 磁碟）能不能給預簽網址
    public static function signable(): bool
    {
        return self::enabled() && (self::$signUsing !== null || config('filesystems.disks.avatars.driver') === 's3');
    }

    // 頭像小圖（partials/avatar）
    public static function avatar(User $user, ?User $viewer): string
    {
        $prof = $user->profile;
        $fallback = route('photos.show', $user) . '?v=' . $prof?->photo_updated_at?->timestamp . '&s=t';
        if (! $prof || ! $prof->imageVisibleTo('photo', $viewer)) {
            return $fallback;
        }

        return self::thumb($prof->photo_path, 320, true) ?? $fallback;
    }

    // 相簿：$thumb＝格子用的小圖（480 正方形），否則原圖（點開放大）
    // 相簿不是公開內容：原圖一律走站內路由（每次檢查權限），只有縮圖直連（小布 12/19 審查）
    public static function album(AlbumPhoto $photo, ?User $viewer, bool $thumb): string
    {
        $fallback = route('album.show', $photo) . ($thumb ? '?s=t' : '');
        if (! $thumb || $photo->path === '' || ! $viewer || ! $photo->visibleTo($viewer)) {
            return $fallback;
        }

        return self::thumb($photo->path, 480, true) ?? $fallback;
    }

    // 日記附圖：$medium＝頁面上顯示的縮小版（長邊 960、不裁），否則原圖
    public static function diary(Diary $diary, ?User $viewer, bool $medium): string
    {
        $fallback = route('diaries.image', $diary) . '?v=' . $diary->image_updated_at?->timestamp . ($medium ? '&s=m' : '');
        // 日記要登入才看得到：原圖一律走站內路由，只有縮小版直連
        if (! $medium || ! $viewer || ! $diary->imageVisibleTo($viewer)) {
            return $fallback;
        }

        return self::thumb($diary->image_path, 960, false) ?? $fallback;
    }

    // 愛的見證照片（原圖；公開的故事沒登入也看得到）
    public static function story(LoveStory $story, ?User $viewer): string
    {
        $fallback = route('love-stories.photo', $story);
        // 只有已公開（沒登入也看得到）的見證直連；審核中、退回的照片走站內路由
        if (! $story->photo_path || ! $story->visibleTo(null)) {
            return $fallback;
        }

        return self::original($story->photo_path) ?? $fallback;
    }

    // 原圖的直接網址；給不出來回 null。只給公開內容用（舊站照片的網址撤不回來）
    private static function original(?string $path): ?string
    {
        if (! self::enabled() || $path === null || $path === '') {
            return null;
        }
        if (PhotoStore::isLegacy($path)) {
            return PhotoStore::legacyPublicUrl($path);
        }

        return self::signable() ? self::sign($path) : null;
    }

    // 縮圖的直接網址：已經推上 R2 的才給（本機有記號檔），不然回 null（站內路由會做縮圖、推上去）
    public static function thumb(?string $path, int $size, bool $crop): ?string
    {
        if (! self::signable() || $path === null || $path === '') {
            return null;
        }
        $key = PhotoStore::thumbKey($path, $size, $crop);

        return PhotoStore::thumbOnR2($key) ? self::sign($key) : null;
    }

    private static function sign(string $key): ?string
    {
        if (self::$signUsing !== null) {
            return (self::$signUsing)($key);
        }
        try {
            $disk = Storage::disk('avatars');
            $client = $disk->getClient();
            $start = intdiv(time(), 86400) * 86400;
            $cmd = $client->getCommand('GetObject', [
                'Bucket' => config('filesystems.disks.avatars.bucket'),
                'Key' => $disk->path($key),
            ]);

            return (string) $client->createPresignedRequest($cmd, $start + 2 * 86400, ['start_time' => $start])->getUri();
        } catch (Throwable) {
            return null; // 簽不出來就走站內路由
        }
    }
}
