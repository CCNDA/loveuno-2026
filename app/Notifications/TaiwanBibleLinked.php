<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// D-10 台灣聖經網登入：綁定成功寄到愛諾園信箱，萬一不是本人綁的，本人才知道、可以解除（小布審 1b200e4 ①）
class TaiwanBibleLinked extends Notification
{
    public function __construct(private string $name, private string $tbtU)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('您的愛諾園帳號綁定了台灣聖經網帳號｜愛諾園')
            ->greeting($this->name . ' 您好：')
            ->line('您的愛諾園帳號剛剛綁定了台灣聖經網帳號「' . $this->tbtU . '」。以後從台灣聖經網連過來，會直接登入這個愛諾園帳號。')
            ->line('如果這不是您的台灣聖經網帳號，或不是您本人綁的：請登入愛諾園，到「帳號管理」按「解除綁定」，並寫信到 ' . config('loveuno.contact_email') . ' 跟我們聯繫。')
            ->action('到帳號管理', route('center.account'))
            ->salutation('愛諾園祝您平安、喜樂！');
    }
}
