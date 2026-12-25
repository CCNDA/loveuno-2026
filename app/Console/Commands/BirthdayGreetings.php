<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\BirthdayGreeting;
use App\Support\Points;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

// 會員生日祝福＋送點數（熊叔叔 2026-12-25 TG：「需要有一個會員生日祝福和贈送點數30點，需要EMAIL寄送」；Asana 1221833942119364）。
// 每天台北 08:00 跑：今天生日（會員自己填的月／日）的會員 → 送點數（一年一次）→ 寄生日祝福信。
// 2/29 生日的人：平年在 2/28 送。
// 先給點再寄信：給點用 Points::award 的唯一鍵（type birthday、ref 年份）領取，同一年只會領到一次，
// 兩支同時跑或重跑也只有領到的那支寄信。
// 預設關閉（LOVEUNO_BIRTHDAY_ENABLED）：測試站先開，公測站／正式站照上線流程開。
class BirthdayGreetings extends Command
{
    protected $signature = 'members:birthday {--dry-run : 只列出今天會祝福誰，不給點、不寄信（設定沒開也能看）}';

    protected $description = '會員生日祝福：今天生日的會員送點數、寄祝福信（預設關閉）';

    public const TYPE = 'birthday';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! config('loveuno.birthday.enabled') && ! $dry) {
            $this->info('生日祝福沒開（LOVEUNO_BIRTHDAY_ENABLED），不處理。');

            return 0;
        }
        if (config('loveuno.beta_readonly') && ! $dry) {
            $this->info('公測唯讀中，不給點、不寄信。');

            return 0;
        }

        $today = now();
        $points = (int) config('loveuno.birthday.points', 30);
        $given = [];
        $mailed = 0;
        foreach (self::candidates($today)->orderBy('id')->get() as $u) {
            if ($dry) {
                $given[] = $u->id;

                continue;
            }
            if (! Points::award($u, self::TYPE, (string) $today->year, $points, '生日祝福')) {
                continue; // 今年已經給過（重跑、或另一支先領走）
            }
            $given[] = $u->id;
            if (config('loveuno.birthday.respect_notify_email', true) && ! $u->notify_email) {
                continue; // 會員關了「Email 通知」：點數照送，不寄信
            }
            try {
                $u->notify(new BirthdayGreeting($points));
                $mailed++;
            } catch (\Throwable $e) {
                Log::warning('members:birthday 寄信失敗', ['user_id' => $u->id, 'error' => $e->getMessage()]);
            }
        }
        $this->info(sprintf('%s今天生日：%d 人%s %s', $dry ? '（試跑）' : '', count($given), $dry ? '' : "，寄信 {$mailed} 封", implode(',', $given)));

        return 0;
    }

    // 今天生日、帳號正常、email 驗證過的會員。2/28 且今年不是閏年時，2/29 生日的人也算
    public static function candidates(Carbon $today): Builder
    {
        $m = (int) $today->month;
        $d = (int) $today->day;
        $leapDayToo = $m === 2 && $d === 28 && ! $today->isLeapYear();

        return User::query()
            ->whereNull('deleted_at')
            ->whereNull('suspended_at')
            ->where('is_active', true)
            ->where('is_demo', false)
            ->whereNotNull('email_verified_at')
            ->whereHas('profile', function (Builder $p) use ($m, $d, $leapDayToo) {
                $p->where('birth_month', $m)->where(function (Builder $q) use ($d, $leapDayToo) {
                    $q->where('birth_day', $d);
                    if ($leapDayToo) {
                        $q->orWhere('birth_day', 29);
                    }
                });
            });
    }
}
