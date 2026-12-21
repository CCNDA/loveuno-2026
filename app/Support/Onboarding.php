<?php

namespace App\Support;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;

// 新會員開通流程（熊叔叔 2026-12-21 TG，小秘信 R-mira 1a298aa39e6c3d15）：
//   註冊 → Email 驗證 → 手機認證 → 填個人資料 → 寫自我介紹 → 開通。沒填完不算開通，每次登入都先導到還沒填的那頁。
//   熊叔叔 12/21 21:3x（小秘轉）：「未設定個人資料和自我介紹，應該也要引導到設定個人資料和自我介紹」→ 自我介紹的必填也要填。
// 開通＝users.profile_completed_at 有值。上線前已經有的帳號（含舊站匯入）migration 一律補上，不受影響。
class Onboarding
{
    // 個人資料頁的必填（跟 ProfileController::profileRules 的 required 一致；性別、出生年註冊時就填了）
    public const REQUIRED_PROFILE = ['gender', 'birth_year', 'faith', 'marital', 'children', 'education', 'blood_type', 'smoking', 'drinking'];

    public const TO_INTRO_STATUS = '個人資料好了！最後一步：寫好自我介紹（標「必填」的都要填），帳號就開通了（會自動存檔）。';

    public const WELCOME_STATUS = '帳號開通了，歡迎來到愛諾園！';

    public const WELCOME_NOTE_STATUS = '帳號開通了，歡迎來到愛諾園！我們傳了一張歡迎紙條給您，可以到「傳紙條」看看。';

    public const TO_PROFILE_STATUS = '還差一步：請填好個人資料和自我介紹（標「必填」的都要填），帳號就開通了（會自動存檔）。';

    // 沒開通也能進的會員頁（其他會員頁都導到個人資料頁）
    public const ALLOWED_ROUTES = [
        'profile.edit', 'profile.update', 'profile.patch',
        'profile.intro', 'profile.intro.patch', 'profile.intro.update', 'bible.verse', 'churches.search', // 自我介紹頁（含經文帶出、教會建議）
        'photo.edit', 'photo.update', 'photo.destroy', 'cover.preset', 'cover.preset.patch', // 個人資料頁上的大頭照區塊
        'logout', 'center.account', 'center.password', 'settings.patch', 'settings.update', 'settings.delete', 'settings.destroy',
        'settings.network', 'push.subscribe', 'push.unsubscribe', // 帳號設定頁上的網路檢測、推播開關（小雙 12/21）
    ];

    public static function done(User $user): bool
    {
        return $user->is_admin || $user->profile_completed_at !== null;
    }

    // 沒開通的人被擋下來時導去哪（中介層、首頁共用）
    public static function redirectFor(User $user): \Illuminate\Http\RedirectResponse
    {
        return self::nextRoute($user) === 'profile.edit'
            ? redirect()->route('profile.edit')->with('status', self::TO_PROFILE_STATUS)
            : redirect()->route('profile.intro')->with('status', self::TO_INTRO_STATUS);
    }

    // 沒開通也能打的請求：放行清單，加上看自己的照片（剛上傳還沒推上 R2 時，大頭照走站內 photos.show；小布、小雙 12/21）
    // 不整條放行 photos.show：沒開通的人不該看別人的照片
    public static function allowedRequest(\Illuminate\Http\Request $request, User $user): bool
    {
        if ($request->routeIs(...self::ALLOWED_ROUTES)) {
            return true;
        }
        if ($request->routeIs('photos.show')) {
            $owner = $request->route('user');

            return (int) (is_object($owner) ? $owner->getKey() : $owner) === $user->id;
        }

        return false;
    }

    // 歡迎紙條的協會帳號；沒設定是 0
    public static function welcomeSenderId(): int
    {
        return max(0, (int) config('loveuno.welcome_sender_id'));
    }

    public static function isWelcomeSender(User $user): bool
    {
        $id = self::welcomeSenderId();

        return $id > 0 && $user->id === $id;
    }

    // 自我介紹頁的必填（跟 ProfileController::introRules 的 required 一致）：個人標題、慣用語言、興趣、自我介紹 30 字以上
    public static function introFilled(?Profile $profile): bool
    {
        return $profile !== null
            && trim((string) $profile->headline) !== ''
            && ! empty($profile->languages) && ! empty($profile->hobbies)
            && mb_strlen(trim((string) $profile->intro)) >= 30;
    }

    // 舊帳號（已開通、但檔案沒填齊）的溫和提醒（熊叔叔 12/21 按甲：不擋，登入後上方提醒、可以關、填齊就不再出現）
    // 回傳 ['labels' => [缺的欄位名稱...], 'route' => 先去哪一頁]；都填齊回 null
    private const PROFILE_LABELS = ['faith' => '信仰', 'marital' => '婚姻狀況', 'children' => '子女', 'education' => '學歷', 'blood_type' => '血型', 'smoking' => '抽菸', 'drinking' => '喝酒'];

    public static function missing(User $user): ?array
    {
        $p = $user->profile;
        $profileMissing = [];
        foreach (self::PROFILE_LABELS as $f => $label) {
            if (! $p || $p->{$f} === null || trim((string) $p->{$f}) === '') {
                $profileMissing[] = $label;
            }
        }
        $introMissing = [];
        if (! $p || trim((string) $p->headline) === '') {
            $introMissing[] = '個人標題';
        }
        if (! $p || empty($p->languages)) {
            $introMissing[] = '慣用語言';
        }
        if (! $p || empty($p->hobbies)) {
            $introMissing[] = '興趣';
        }
        if (! $p || mb_strlen(trim((string) $p->intro)) < 30) {
            $introMissing[] = '自我介紹（30 字以上）';
        }
        if (! $profileMissing && ! $introMissing) {
            return null;
        }

        return ['labels' => [...$profileMissing, ...$introMissing], 'route' => $profileMissing ? 'profile.edit' : 'profile.intro'];
    }

    // 還沒開通的人該去哪一頁：個人資料沒填完 → 個人資料；填完了 → 自我介紹
    public static function nextRoute(User $user): string
    {
        return self::profileFilled($user) ? 'profile.intro' : 'profile.edit';
    }

    public static function profileFilled(User $user, ?Profile $profile = null): bool
    {
        $profile ??= Profile::where('user_id', $user->id)->first();
        if (! $profile || trim((string) $user->name) === '') {
            return false;
        }
        foreach (self::REQUIRED_PROFILE as $f) {
            if ($profile->{$f} === null || trim((string) $profile->{$f}) === '') {
                return false;
            }
        }

        return true;
    }

    // 個人資料存檔（整頁存或自動存）後叫：必填都有了、還沒開通 → 開通＋傳歡迎紙條。
    // 這次剛開通 → 回傳要給會員看的歡迎訊息（有真的傳出紙條才提紙條；小雙 12/21）；其他回 null
    public static function completeIfFilled(User $user): ?string
    {
        if (self::done($user)) {
            return null;
        }
        $profile = Profile::where('user_id', $user->id)->first();
        if (! self::profileFilled($user, $profile) || ! self::introFilled($profile)) {
            return null;
        }
        // 兩個請求同時存檔只開通一次
        $n = User::whereKey($user->id)->whereNull('profile_completed_at')->update(['profile_completed_at' => now()]);
        $user->refresh();
        if ($n !== 1) {
            return null;
        }

        return self::sendWelcomeNote($user) ? self::WELCOME_NOTE_STATUS : self::WELCOME_STATUS;
    }

    // 第一則訊息：由協會帳號（config loveuno.welcome_sender_id）傳歡迎紙條；沒設定或帳號不在就不傳。
    // 傳失敗不擋開通（帳號已經開通了，只記 log；小布 12/21）。回傳「有傳出去」
    public static function sendWelcomeNote(User $user): bool
    {
        $senderId = self::welcomeSenderId();
        if ($senderId <= 0 || $senderId === $user->id || ! User::whereKey($senderId)->exists()) {
            return false;
        }
        try {
            return self::writeWelcomeNote($user, $senderId);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('歡迎紙條傳送失敗', ['user' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private static function writeWelcomeNote(User $user, int $senderId): bool
    {
        $note = new Note([
            'title' => '歡迎來到愛諾園',
            'body' => "{$user->name} 您好，歡迎來到愛諾園！您的帳號已經開通了。\n\n"
                . "接下來可以：\n"
                . "1. 到「自我介紹」寫幾句話、放上大頭照，讓別人更認識您。\n"
                . "2. 到「身份認證」做職業、教會等認證，可以拿愛積點，也讓別人更放心。\n"
                . "3. 寫一篇心情日記，或到「認識朋友」看看其他會員。\n\n"
                . "有任何問題，直接回這張紙條就可以。願神祝福您在這裡的每一段相遇。",
        ]);
        $note->sender_id = $senderId;
        $note->recipient_id = $user->id;
        $note->save();

        return true;
    }
}
