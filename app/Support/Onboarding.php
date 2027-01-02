<?php

namespace App\Support;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;

// 新會員開通流程（熊叔叔 2026-12-21 TG，小秘信 R-mira 1a298aa39e6c3d15）：
//   註冊 → Email 驗證 → 手機認證 → 填個人資料 → 寫自我介紹 → 開通。沒填完不算開通，每次登入都先導到還沒填的那頁。
//   熊叔叔 12/21 21:3x（小秘轉）：「未設定個人資料和自我介紹，應該也要引導到設定個人資料和自我介紹」→ 自我介紹的必填也要填。
//   熊叔叔 12/23 21:0x～21:1x TG：自我介紹完還要設定交友條件、「直接導引到下一步到交友條件都設定完」、
//   「沒有設定完就是登入後就又回到設定的位置」→ 個人資料 → 自我介紹 → 交友條件（center.preferences），交友條件按存檔才開通。
// 開通＝users.profile_completed_at 有值。上線前已經有的帳號（含舊站匯入）migration 一律補上，不受影響。
class Onboarding
{
    // 個人資料頁的必填（跟 ProfileController::profileRules 的 required 一致；性別、出生年註冊時就填了）
    public const REQUIRED_PROFILE = ['gender', 'birth_year', 'faith', 'marital', 'children', 'education', 'blood_type', 'smoking', 'drinking'];

    public const TO_INTRO_STATUS = '個人資料好了！下一步：寫好自我介紹（標「必填」的都要填，會自動存檔）。';

    // 自我介紹剛寫好、帶去交友條件時
    public const TO_PREFS_STATUS = '自我介紹好了！最後一步：設定交友條件（沒選的就是不拘），按「完成，開通帳號」就開通了。';

    // 前兩步都好了、交友條件還沒按存檔：登入或打別的會員頁被帶回來時
    public const PREFS_PENDING_STATUS = '還差最後一步：設定交友條件（沒選的就是不拘），按「完成，開通帳號」就開通了。';

    public const WELCOME_STATUS = '帳號開通了，歡迎來到愛諾園！';

    public const WELCOME_NOTE_STATUS = '帳號開通了，歡迎來到愛諾園！我們傳了一張歡迎紙條給您，可以到「傳紙條」看看。';

    public const TO_PROFILE_STATUS = '帳號還沒開通：請依序填好個人資料、自我介紹（標「必填」的都要填，會自動存檔），再設定交友條件，帳號就開通了。';

    // 沒開通也能進的會員頁（其他會員頁都導到個人資料頁）
    public const ALLOWED_ROUTES = [
        'profile.edit', 'profile.update', 'profile.patch',
        'profile.intro', 'profile.intro.patch', 'profile.intro.update', 'bible.verse', 'churches.search', // 自我介紹頁（含經文帶出、教會建議）
        'photo.edit', 'photo.update', 'photo.destroy', 'photo.review.cancel', 'cover.preset', 'cover.preset.patch', // 個人資料頁上的大頭照區塊
        'logout', 'center.account', 'center.password', 'settings.patch', 'settings.update', 'settings.delete', 'settings.destroy',
        'settings.network', 'push.subscribe', 'push.unsubscribe', // 帳號設定頁上的網路檢測、推播開關（小雙 12/21）
        'center.preferences', 'center.preferences.update', 'center.preferences.patch', // 開通第三步：交友條件（熊叔叔 12/23）
    ];

    public static function done(User $user): bool
    {
        return $user->isOpened();
    }

    // 沒開通的人被擋下來時導去哪（中介層、首頁共用）
    public static function redirectFor(User $user): \Illuminate\Http\RedirectResponse
    {
        return match (self::nextRoute($user)) {
            'profile.edit' => redirect()->route('profile.edit')->with('status', self::TO_PROFILE_STATUS),
            'profile.intro' => redirect()->route('profile.intro')->with('status', self::TO_INTRO_STATUS),
            default => redirect()->route('center.preferences')->with('status', self::PREFS_PENDING_STATUS),
        };
    }

    // 沒開通也能打的請求：放行清單，加上看自己的照片（剛上傳還沒推上 R2 時，大頭照走站內 photos.show；小布、小雙 12/21）
    // 不整條放行 photos.show：沒開通的人不該看別人的照片
    public static function allowedRequest(\Illuminate\Http\Request $request, User $user): bool
    {
        if ($request->routeIs(...self::ALLOWED_ROUTES)) {
            return true;
        }
        if ($request->routeIs('photos.show', 'photos.review')) { // photos.review：自己送審中的那張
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

    // 開通流程用：交友條件存過沒（按過存檔或自動存過都算；四項都「不限」也算）。提醒條另用 Profile::hasSetPreferences（含舊站匯入的條件）
    public static function preferencesSaved(?Profile $profile): bool
    {
        return $profile !== null && $profile->preferences_saved_at !== null;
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
        // 熊叔叔 12/23：開通多了交友條件一步，提醒條也照著多一項
        // 判斷跟「認識朋友」一樣：存過、或舊站匯入的條件有填都算設過（小布 12/23：只看存檔時間，舊站設過的人每次登入都被提醒）
        $prefsMissing = $p?->hasSetPreferences() ? [] : ['交友條件'];
        if (! $profileMissing && ! $introMissing && ! $prefsMissing) {
            return null;
        }

        return ['labels' => [...$profileMissing, ...$introMissing, ...$prefsMissing],
            'route' => $profileMissing ? 'profile.edit' : ($introMissing ? 'profile.intro' : 'center.preferences')];
    }

    // 還沒開通的人該去哪一頁：個人資料沒填完 → 個人資料；自我介紹沒寫完 → 自我介紹；都好了 → 交友條件（按存檔才開通）
    public static function nextRoute(User $user): string
    {
        $profile = Profile::where('user_id', $user->id)->first();
        if (! self::profileFilled($user, $profile)) {
            return 'profile.edit';
        }

        return self::introFilled($profile) ? 'center.preferences' : 'profile.intro';
    }

    // 前兩步（個人資料、自我介紹）都好了沒：好了就該帶去交友條件
    public static function readyForPreferences(User $user): bool
    {
        return self::nextRoute($user) === 'center.preferences';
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

    // 開通流程最後一步：交友條件「按存檔」（不是自動存檔）後叫。個人資料、自我介紹必填都有了、交友條件存過、還沒開通 → 開通＋傳歡迎紙條。
    // 自動存檔不開通：交友條件每改一欄就自動存，改第一欄就開通、彈走，就設不完其他條件了（熊叔叔 12/23「到交友條件都設定完」）。
    // 這次剛開通 → 回傳要給會員看的歡迎訊息（有真的傳出紙條才提紙條；小雙 12/21）；其他回 null
    public static function completeAfterPreferences(User $user): ?string
    {
        if (self::done($user)) {
            return null;
        }
        $profile = Profile::where('user_id', $user->id)->first();
        if (! self::profileFilled($user, $profile) || ! self::introFilled($profile) || ! self::preferencesSaved($profile)) {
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
