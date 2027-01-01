<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // AWS 簡訊（App\Support\Sms）：不自動重試，免得逾時其實寄出了又寄一次
        $this->app->singleton(\Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client::class, fn () => new \Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client([
            'version' => '2022-03-31',
            'region' => config('loveuno.sms.aws_region'),
            'credentials' => ['key' => (string) config('loveuno.sms.aws_key'), 'secret' => (string) config('loveuno.sms.aws_secret')],
            'retries' => 0,
            'http' => ['connect_timeout' => 10, 'timeout' => 20],
        ]));
    }

    public function boot(): void
    {
        // 公測：每筆 Eloquent 寫入記 audit、要回寫舊站的排進 outbox（config loveuno.beta_audit；Asana 1220586286066431）
        foreach (['created', 'updated', 'deleted'] as $ev) {
            \Illuminate\Support\Facades\Event::listen("eloquent.{$ev}: *", function (string $name, array $data) use ($ev) {
                if (($data[0] ?? null) instanceof \Illuminate\Database\Eloquent\Model) {
                    \App\Support\BetaChangeRecorder::record($ev, $data[0]);
                }
            });
        }

        // 退信的人重新驗證了原本的信箱 → 清掉退信標記（改信箱的在 EmailChangeController::confirm 清）
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Verified::class, function ($event) {
            if ($event->user instanceof \App\Models\User) {
                $event->user->clearEmailBounce();
            }
        });
        // 登入成功（帳密、「記住我」cookie 自動登入都會觸發）：記最後登入、久未登入關閉的重新出現
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            if ($event->user instanceof \App\Models\User) {
                $event->user->markLoggedIn();
            }
        });
        // 註冊：同一個 IP 一小時最多 5 次（擋灌帳號）
        RateLimiter::for('register', fn ($request) => Limit::perHour(5)->by($request->ip()));

        // 驗證信改中文
        VerifyEmail::toMailUsing(fn ($notifiable, string $url) => (new MailMessage)
            ->subject('請驗證您的電子郵件｜愛諾園')
            ->greeting($notifiable->name . ' 您好：')
            ->line('謝謝您加入愛諾園！請按下面的按鈕驗證電子郵件，連結 60 分鐘內有效。')
            ->action('驗證電子郵件', $url)
            ->line('如果這不是您申請的，請不用理會這封信。')
            ->salutation('愛諾園祝您平安、喜樂！'));

        // 重設密碼信改中文（連結 60 分鐘有效＝config auth.passwords.users.expire）
        ResetPassword::toMailUsing(fn ($notifiable, string $token) => (new MailMessage)
            ->subject('重設密碼｜愛諾園')
            ->greeting($notifiable->name . ' 您好：')
            ->line('有人申請重設您在愛諾園的密碼。請按下面的按鈕設定新密碼，連結 60 分鐘內有效，只能用一次。')
            ->action('重設密碼', route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]))
            ->line('如果這不是您申請的，請不用理會這封信，您的密碼不會改變。')
            ->salutation('愛諾園祝您平安、喜樂！'));

        // 畫面上顯示幾點幾分時用 ->shown()：換成會員所在的時區（DisplayTimezone；熊叔叔 10/29「直接偵測」）
        \Illuminate\Support\Carbon::macro('shown', function () {
            /** @var \Illuminate\Support\Carbon $this */
            return $this->copy()->setTimezone(app()->bound('display_tz') ? app('display_tz') : config('app.timezone'));
        });

        // 頁尾版本號（熊叔叔 10/23 通則：每站都要有版本資訊），來源是根目錄 VERSION
        $file = base_path('VERSION');
        View::share('appVersion', is_readable($file) ? trim((string) file_get_contents($file)) : 'dev');
    }
}
