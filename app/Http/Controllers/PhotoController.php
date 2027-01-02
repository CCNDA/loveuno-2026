<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Models\User;
use App\Support\AvatarImage;
use App\Support\PhotoStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

// 大頭照：上傳後先送審，站上照舊顯示原本那張（沒有就是名字的第一個字）；管理員通過才換上去，不通過就維持原狀。
// 送審中的那張只有本人（設定頁）和管理員（審核頁）看得到。
// 檔案放在 avatars 磁碟（測試站是本機私有目錄，正式站可以用 AVATAR_DISK_DRIVER 換成 R2 私有 bucket），
// 不放 public/，一律經過這裡檢查登入與權限才送出。
// 哪一種由 route 的 kind 決定（routes/web.php 用 ->defaults('kind', ...)）。
class PhotoController extends Controller
{
    // 寬、高、最小寬、最小高、名稱、回到哪個編輯頁。封面最小 900×300：再小就會被放大超過 1.33 倍、變模糊
    public const KINDS = [
        'photo' => ['w' => 600, 'h' => 600, 'min_w' => 200, 'min_h' => 200, 'label' => '大頭照', 'edit' => 'profile.edit'],  // 2026-12-15 熊叔叔：搬到個人資料頁（原本 11/6 併在自我介紹）
    ];

    public function edit(Request $request): RedirectResponse
    {
        $kind = $this->kind($request);

        return redirect()->to(route(self::KINDS[$kind]['edit']) . '#photo-title'); // 大頭照在個人資料編輯頁（熊叔叔 12/15）
    }

    public function update(Request $request): RedirectResponse
    {
        $kind = $this->kind($request);
        $cfg = self::KINDS[$kind];
        // 錯誤放 photo 這一組：大頭照區塊嵌在自我介紹頁，用預設那組的話，自我介紹存檔失敗時大頭照區塊也會跳「沒有上傳成功」（小霏 12/12 補測）
        $request->validateWithBag('photo', [
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120',
                sprintf('dimensions:min_width=%d,min_height=%d,max_width=6000,max_height=6000', $cfg['min_w'], $cfg['min_h'])],
        ], [
            'photo.mimes' => '請選 JPG、PNG 或 WebP 的照片。',
            'photo.max' => '照片太大了，請選 5MB 以下的。',
            'photo.dimensions' => sprintf('照片的寬要在 %d～6000、高要在 %d～6000 像素之間。', $cfg['min_w'], $cfg['min_h']),
        ], ['photo' => '照片']);

        try {
            $jpeg = AvatarImage::fromUpload($request->file('photo')->getRealPath(), $cfg['w'], $cfg['h']);
        } catch (RuntimeException) {
            return back()->withErrors(['photo' => '這個檔案讀不出來，請換一張照片試試看。'], 'photo');
        }

        $path = Str::random(40) . '.jpg';
        if (! PhotoStore::save($path, $jpeg)) {
            return back()->withErrors(['photo' => '照片沒有存好，原本的照片沒有變。請過一會兒再試一次。'], 'photo');
        }
        // 先放在送審欄位，站上照舊顯示原本那張；管理員通過才換（Admin\PhotoReviewController）
        $profile = $this->profileOf($request->user());
        $old = DB::transaction(function () use ($profile, $path) {
            $p = Profile::lockForUpdate()->findOrFail($profile->user_id); // 管理員可能正在審上一張
            $old = $p->photo_review_path;
            $p->forceFill(['photo_review_path' => $path, 'photo_review_status' => 'pending', 'photo_review_reason' => '', 'photo_review_at' => now()])->save();

            return $old;
        });
        PhotoStore::delete($old, $kind . '_replace', (int) $profile->user_id);

        return redirect()->to(route($cfg['edit']) . '#photo-title')->with('status', $cfg['label'] . '上傳好了，管理員審核通過後才會換上去。');
    }

    // 刪掉站上現在顯示的那張。送審中的不動（那張有自己的「不換了」）
    public function destroy(Request $request): RedirectResponse
    {
        $kind = $this->kind($request);
        $profile = $this->profileOf($request->user());
        $old = DB::transaction(function () use ($profile) {
            $p = Profile::lockForUpdate()->findOrFail($profile->user_id);
            $old = $p->photo_path;
            $p->forceFill(['photo_path' => null, 'photo_status' => '', 'photo_updated_at' => now()])->save();

            return $old;
        });
        PhotoStore::delete($old, $kind . '_delete', (int) $profile->user_id); // 舊站搬來的（legacy:）不刪原檔、記到 legacy_photo_removals

        return redirect()->to(route(self::KINDS[$kind]['edit']) . '#photo-title')->with('status', self::KINDS[$kind]['label'] . '刪掉了。');
    }

    // 不換了：收回送審中的那張，站上那張不變
    public function cancelReview(Request $request): RedirectResponse
    {
        $profile = $this->profileOf($request->user());
        $old = DB::transaction(function () use ($profile) {
            $p = Profile::lockForUpdate()->findOrFail($profile->user_id);
            if ($p->photo_review_status !== 'pending') {
                return false; // 剛好審完了
            }
            $old = $p->photo_review_path;
            $p->forceFill(['photo_review_path' => null, 'photo_review_status' => '', 'photo_review_reason' => '', 'photo_review_at' => null])->save();

            return $old;
        });
        if ($old !== false) {
            PhotoStore::delete($old, 'photo_cancel', (int) $profile->user_id);
        }

        return redirect()->to(route('profile.edit') . '#photo-title')->with('status', $old === false ? '這張照片剛剛審核完了，請看下面的結果。' : '送審的照片收回了。');
    }

    // 送審中的那張：設定頁（本人）和後台審核頁（管理員）用。不留快取，審完就打不開
    public function showReview(Request $request, User $user): Response
    {
        $profile = $user->profile;
        abort_unless($profile && $profile->photoInReviewVisibleTo($request->user()), 404);
        $img = PhotoStore::read($profile->photo_review_path);
        abort_unless($img !== null, 404);

        return response($img['bytes'], 200, ['Content-Type' => $img['type'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function show(Request $request, User $user): Response
    {
        $kind = $this->kind($request);
        $profile = $user->profile;
        abort_unless($profile && $profile->imageVisibleTo($kind, $request->user()), 404);
        // ?s=t：頭像用的小圖（partials/avatar）。權限檢查跟大圖同一套，只是內容換成縮圖。
        $thumb = $request->query('s') === 't';
        $path = $profile->{$kind . '_path'};
        $img = $thumb ? PhotoStore::thumb($path) : PhotoStore::read($path);
        abort_unless($img !== null, 404);

        return response($img['bytes'], 200, [
            'Content-Type' => $img['type'],
            // 網址帶 ?v=照片更新時間，換照片網址就變，所以小圖可以讓瀏覽器留久一點
            'Cache-Control' => $thumb ? 'private, max-age=604800' : 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function kind(Request $request): string
    {
        $kind = (string) ($request->route('kind') ?? 'photo');
        abort_unless(isset(self::KINDS[$kind]), 404);

        return $kind;
    }

    private function profileOf(User $user): Profile
    {
        return $user->profile ?? Profile::create(['user_id' => $user->id]);
    }
}
