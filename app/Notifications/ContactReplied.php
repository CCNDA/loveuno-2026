<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// D-07：管理員在後台回「聯絡我們」的來信，寄到對方填的 Email（熊叔叔 2026-12-12 TG 選甲）。
// 寄件人是愛諾園（mail.from），Reply-To 是愛諾園的聯絡信箱：會員看不到管理員自己的信箱，直接按回覆就回到協會。
// 信裡只放管理員寫的回覆，不放對方當初寫的內容（Email 是對方自己填的，萬一填錯不會把內容寄給別人；同 FeedbackReplied）。
class ContactReplied extends Notification
{
    public function __construct(private ContactMessage $msg, private string $reply)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('回覆您的來信（第 ' . $this->msg->id . ' 封）｜愛諾園')
            ->greeting('您好：')
            ->line('謝謝您在 ' . $this->msg->created_at->shown()->format('Y/n/j') . ' 透過「聯絡我們」來信，以下是愛諾園的回覆：');
        foreach (preg_split('/\R/u', $this->reply) as $line) {
            $mail->line($line);
        }

        return $mail
            ->line('有其他問題，直接回覆這封信就可以。')
            ->replyTo(config('loveuno.contact_email'), '愛諾園')
            ->salutation('愛諾園祝您平安、喜樂！');
    }
}
