<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// 生日祝福信（members:birthday，熊叔叔 2026-12-25 TG；Asana 1221833942119364）。
// 「Email 通知」關掉也寄（熊叔叔 12/25 TG 乙），所以信末不寫「可以關掉 Email 通知」。只寄給本人：稱呼用會員自己的暱稱，不放生日日期、年齡（信箱外流時不洩漏個資）。
class BirthdayGreeting extends Notification
{
    public function __construct(public int $points)
    {
    }

    // 換行收成空白、Markdown 特殊字元前加反斜線：暱稱長不出連結、標題（跟新朋友配對通知同一套，小雙 12/25 審配對信時提的）
    public static function plain(string $s): string
    {
        $one = preg_replace('/\s+/u', ' ', $s) ?? str_replace(["\r", "\n"], ' ', $s);

        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~=:])/u', '\\\\$1', $one) ?? $one;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('[愛諾園] 生日快樂！送您 ' . $this->points . ' 點生日禮')
            ->greeting('親愛的 ' . self::plain((string) $notifiable->name) . '：平安') // 暱稱是會員自己取的：跳脫 Markdown
            ->line('今天是您的生日，愛諾園全體同工祝您生日快樂！')
            ->line('民數記 6:24-26「願耶和華賜福給你，保護你。願耶和華使他的臉光照你，賜恩給你。願耶和華向你仰臉，賜你平安。」')
            ->line('我們已經送您 ' . $this->points . ' 點生日禮，可以到「會員中心 → 愛積點」看看。')
            ->action('看我的愛積點', route('center.points'))
            ->salutation('愛諾園祝您平安、喜樂！');
    }
}
