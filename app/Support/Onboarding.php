<?php

namespace App\Support;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;

// 新會員開通流程（熊叔叔 2026-12-21 TG，小秘信 R-mira 1a298aa39e6c3d15）：
//   註冊 → Email 驗證 → 手機認證 → 填個人資料 → 開通。個人資料沒填完不算開通，每次登入都先導到個人資料頁。
// 開通＝users.profile_completed_at 有值。上線前已經有的帳號（含舊站匯入）migration 一律補上，不受影響。
class Onboarding
{
    // 個人資料頁的必填（跟 ProfileController::profileRules 的 required 一致；性別、出生年註冊時就填了）
    public const REQUIRED_PROFILE = ['gender', 'birth_year', 'faith', 'marital', 'children', 'education', 'blood_type', 'smoking', 'drinking'];

    public const WELCOME_STATUS = '帳號開通了，歡迎來到愛諾園！我們傳了一張歡迎紙條給您，可以到「傳紙條」看看。';

    // 沒開通也能進的會員頁（其他會員頁都導到個人資料頁）
    public const ALLOWED_ROUTES = [
        'profile.edit', 'profile.update', 'profile.patch',
        'photo.edit', 'photo.update', 'photo.destroy', 'cover.preset', 'cover.preset.patch', // 個人資料頁上的大頭照區塊
        'logout', 'center.account', 'center.password', 'settings.patch', 'settings.update', 'settings.delete', 'settings.destroy',
    ];

    public static function done(User $user): bool
    {
        return $user->is_admin || $user->profile_completed_at !== null;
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

    // 個人資料存檔（整頁存或自動存）後叫：必填都有了、還沒開通 → 開通＋傳歡迎紙條。回傳「這次剛開通」
    public static function completeIfFilled(User $user): bool
    {
        if ($user->profile_completed_at !== null || ! self::profileFilled($user)) {
            return false;
        }
        // 兩個請求同時存檔只開通一次
        $n = User::whereKey($user->id)->whereNull('profile_completed_at')->update(['profile_completed_at' => now()]);
        $user->refresh();
        if ($n === 1) {
            self::sendWelcomeNote($user);
        }

        return $n === 1;
    }

    // 第一則訊息：由協會帳號（config loveuno.welcome_sender_id）傳歡迎紙條；沒設定或帳號不在就不傳
    public static function sendWelcomeNote(User $user): void
    {
        $senderId = (int) config('loveuno.welcome_sender_id');
        if ($senderId <= 0 || $senderId === $user->id || ! User::whereKey($senderId)->exists()) {
            return;
        }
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
    }
}
