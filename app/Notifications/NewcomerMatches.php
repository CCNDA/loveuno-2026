<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// 新朋友配對通知信（members:match-mail，每週一封；熊叔叔 2026-12-25 TG；Asana 1221833815464088）。
// 熊叔叔 12/25 TG「不放頭像但是要有暱稱」：列新朋友的暱稱（最多 SHOW 位，連到交友檔案、要登入才看得到），不放照片、年齡、地區。
class NewcomerMatches extends Notification
{
    public const SHOW = 10;

    /** @param array<int, array{id:int, name:string}> $friends 符合的新朋友（id、暱稱），最新的在前 */
    public function __construct(public array $friends)
    {
    }

    // Markdown 特殊字元前面加反斜線：會員暱稱不能在信裡長出連結、圖片、標題、粗體
    public static function plain(string $s): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~=:])/u', '\\\\$1', $s);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->friends);
        $m = (new MailMessage)
            ->subject('[愛諾園] 這週有 ' . $count . ' 位新朋友符合您的交友條件')
            ->greeting('親愛的 ' . $notifiable->name . '：平安')
            ->line('這一週愛諾園有 ' . $count . ' 位新朋友加入，符合您設定的交友條件：');
        foreach (array_slice($this->friends, 0, self::SHOW) as $f) {
            // 暱稱是會員自己取的：信件內文走 Markdown，[文字](網址)、**粗體** 這類符號先跳脫，只當文字顯示（HTML 由 Blade 跳脫）
            $m->line('・[' . self::plain($f['name']) . '](' . route('members.show', $f['id']) . ')'); // 暱稱本身連到交友檔案
        }
        if ($count > self::SHOW) {
            $m->line('還有 ' . ($count - self::SHOW) . ' 位，登入後到「認識朋友」看看。');
        }

        return $m->line('回來看看他們的交友檔案吧，或許就是神為您預備的那一位！')
            ->action('到愛諾園看新朋友', route('home'))
            ->line('不想收到這類通知，可以到「會員中心 → 交友條件」把「新朋友配對通知」關掉。')
            ->salutation('愛諾園祝您平安、喜樂！');
    }
}
