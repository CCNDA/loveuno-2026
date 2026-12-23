<?php

namespace App\Notifications;

use App\Models\Feedback;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// 沒登入的人回報時留了 Email：管理員在後台回覆，寄到那個 Email（熊叔叔 2026-12-23 TG 選「要，用 email 回」）。
// 信裡放管理員寫的回覆；不放對方當初寫的內容（Email 是對方自己填的，萬一填錯不會把內容寄給別人）。
// Reply-To 是愛諾園的聯絡信箱，對方直接按回覆就會回到協會。
class FeedbackReplied extends Notification
{
    public function __construct(private Feedback $feedback, private string $reply)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('回覆您的回報（第 ' . $this->feedback->id . ' 則）｜愛諾園')
            ->greeting('您好：')
            ->line('謝謝您在 ' . $this->feedback->created_at->shown()->format('Y/n/j') . ' 送來的回報，以下是愛諾園的回覆：');
        foreach (preg_split('/\R/u', $this->reply) as $line) {
            $mail->line($line);
        }

        return $mail
            ->line('有其他問題，直接回覆這封信就可以。')
            ->replyTo(config('loveuno.contact_email'), '愛諾園')
            ->salutation('愛諾園祝您平安、喜樂！');
    }
}
