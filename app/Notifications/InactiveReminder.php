<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// 久未登入提醒信（members:inactive-stages）。主旨、內文照舊站 mail/06month.txt、12month.txt；
// 舊站半年信的經文出處寫成「創世紀12:8」，實際是創世記 2:18，這裡改正。兩年那段不寄（熊叔叔 2026-12-17 暫停）
class InactiveReminder extends Notification
{
    public function __construct(public int $stage)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = (new MailMessage)->greeting('親愛的 ' . $notifiable->name . '：平安')
            ->line('歡迎您進入基督徒專屬的網路交友園區。');

        if ($this->stage === 2) {
            $m->subject('[愛諾園通知] 一年未登入提醒通知')
                ->line('由於您的愛諾園帳號已有一年的時間未登入，在此發信通知您：')
                ->line('在您回來登入之前，其他會員會暫時搜尋不到您的交友檔案；您登入後就會恢復。')
                ->line('歡迎您隨時登入，回到愛諾園裡分享交流！');
        } else {
            $m->subject('[愛諾園通知] 半年不見了，最近過得好嗎？')
                ->line('您的愛諾園帳號已有半年的時間未登入，歡迎您再次回到愛諾園裡分享交流！')
                ->line('創世記 2:18 耶和華神說：「那人獨居不好，我要為他造一個配偶幫助他。」');
        }

        return $m->line('一男一女的相識與相愛，不但是神所應許的，也是神所喜悅的。')
            ->line('在愛諾園，您可以尋找其他會員的交友檔案，用最安全的方法彼此認識，或許就能找到神為您預備的另一半喔。')
            ->action('登入愛諾園', route('login'));
    }
}
