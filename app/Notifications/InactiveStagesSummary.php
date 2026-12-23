<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

// 久未登入排程每天的處理結果，寄給管理員（LOVEUNO_CONTACT_EMAIL）。舊站 check_mail_queue.php 每天寄給 info@ccnda.org。
// 只放會員編號，不放個資。
class InactiveStagesSummary extends Notification
{
    // $done：[段數 => [會員編號…]]
    public function __construct(private array $done, private int $reset, private Carbon $at)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $names = [1 => '半年（寄提醒信）', 2 => '一年（寄提醒信、別人搜尋不到）', 3 => '兩年（別人搜尋不到，不寄信）'];
        $m = (new MailMessage)->subject('[愛諾園] ' . $this->at->format('Y-m-d') . ' 處理未登入帳號結果');
        foreach ($names as $stage => $name) {
            $ids = $this->done[$stage] ?? [];
            $m->line($name . '：' . count($ids) . ' 人' . ($ids ? '（#' . implode('、#', $ids) . '）' : ''));
        }

        return $m->line('回來登入過、段數歸零：' . $this->reset . ' 人');
    }
}
