<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

// 美國、加拿大（+1）的電信規定：寄簡訊前要先取得同意（預設不勾的方塊＋用途、費用、頻率、退訂說明），並留下紀錄。
// 文字在 resources/views/partials/sms-consent.blade.php；改了那裡的文字，TEXT_VERSION 要一起換，紀錄才對得上當時看到的內容。
class SmsConsent
{
    public const TEXT_VERSION = '2027-01-01-2';

    private const COUNTRIES = ['1'];

    public static function needed(string $country): bool
    {
        return in_array($country, self::COUNTRIES, true);
    }

    public static function record(User $user, string $phone, string $source): void
    {
        DB::table('sms_consents')->insert([
            'user_id' => $user->id,
            'phone' => $phone,
            'text_version' => self::TEXT_VERSION,
            'source' => $source,
            'created_at' => now(),
        ]);
    }
}
