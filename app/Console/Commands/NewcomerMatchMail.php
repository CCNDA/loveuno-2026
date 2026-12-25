<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\NewcomerMatches;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

// 新朋友配對通知（熊叔叔 2026-12-25 TG：「新加入會員配對符合可以主動寄通知信 讓會員有回來意願，交友那邊要多設定一個通知開關」；
// 頻率按「甲 每週一封彙整」；Asana 1221833815464088）。
// 每週六 10:00：上次通知（沒通知過就是 7 天前）之後開通的新會員，符合某位會員交友條件的 → 寄他一封「有 N 位新朋友」。
// 新朋友只算在新站註冊的（legacy_id 是空的）：舊站匯入的帳號匯入時 profile_completed_at 會補成匯入當下，
// 不排除的話切換那週全部舊會員都會被當成新朋友。
// 篩選跟首頁「歡迎新朋友」同一套（手機認證、已開通、別人看得到、未婚、符合交友條件、沒有封鎖關係）。
// 信裡列新朋友暱稱、不放頭像（熊叔叔 12/25 TG「不放頭像但是要有暱稱」），見 NewcomerMatches。
// 預設關閉（LOVEUNO_MATCH_MAIL_ENABLED）：測試站先開，公測站／正式站照上線流程開。
class NewcomerMatchMail extends Command
{
    protected $signature = 'members:match-mail {--dry-run : 只列出會寄給誰、各幾位新朋友，不寄信、不記時間（設定沒開也能看）}';

    protected $description = '新朋友配對通知：上次通知後開通、符合交友條件的新會員，每週寄一封彙整（預設關閉）';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! config('loveuno.match_mail.enabled') && ! $dry) {
            $this->info('新朋友配對通知沒開（LOVEUNO_MATCH_MAIL_ENABLED），不處理。');

            return 0;
        }
        if (config('loveuno.beta_readonly') && ! $dry) {
            $this->info('公測唯讀中，不寄信。');

            return 0;
        }

        $now = now();
        $days = (int) config('loveuno.match_mail.days', 7);
        $oldest = $now->copy()->subDays($days);

        // 先看這段時間有沒有新朋友：沒有就不用一位一位比
        $newIds = self::newcomers($oldest, $now)->pluck('id')->all();
        if (! $newIds) {
            $this->info(sprintf('%s最近 %d 天沒有新開通的會員，不寄。', $dry ? '（試跑）' : '', $days));

            return 0;
        }

        $sent = 0;
        $lines = [];
        self::recipients()->orderBy('id')->chunkById(200, function ($users) use (&$sent, &$lines, $dry, $now, $oldest, $newIds) {
            foreach ($users as $u) {
                $since = $u->match_notified_at && $u->match_notified_at->gt($oldest) ? $u->match_notified_at : $oldest;
                $friends = self::matchesFor($u, $newIds, $since, $now)
                    ->orderByDesc('profile_completed_at')->orderByDesc('id')
                    ->with('profile')->get()
                    ->map(fn ($f) => [
                        'id' => (int) $f->id,
                        'name' => (string) $f->name,
                        // 熊叔叔 12/25 TG 甲「暱稱旁加年齡和地區」＋「搭配一下資訊，不然好單調」：再加一句話介紹（有寫才放）
                        'age' => $f->profile?->age(),
                        'place' => (string) ($f->profile?->live_place ?? ''),
                        'headline' => (string) ($f->profile?->headline ?? ''),
                    ])->all();
                $n = count($friends);
                if ($n === 0) {
                    continue;
                }
                $lines[] = "{$u->id}:{$n}";
                if ($dry) {
                    continue;
                }
                // 先記時間再寄：寄信失敗也不會下一次又從更早算起、重複通知同一批人
                $claimed = User::whereKey($u->id)->where(fn ($w) => $w->whereNull('match_notified_at')->orWhere('match_notified_at', '<', $now))
                    ->update(['match_notified_at' => $now]);
                if ($claimed !== 1) {
                    continue; // 另一支剛處理過
                }
                try {
                    $u->notify(new NewcomerMatches($friends));
                    $sent++;
                } catch (\Throwable $e) {
                    Log::warning('members:match-mail 寄信失敗', ['user_id' => $u->id, 'error' => $e->getMessage()]);
                }
            }
        });
        $this->info(sprintf('%s新開通 %d 位；%s %d 位 %s', $dry ? '（試跑）' : '', count($newIds), $dry ? '會寄' : '寄出', $dry ? count($lines) : $sent, implode(',', $lines)));

        return 0;
    }

    // 這段時間開通、別人看得到的新會員（在新站註冊的）
    public static function newcomers(Carbon $since, Carbon $until): Builder
    {
        return User::query()
            ->whereNull('legacy_id')
            ->whereNull('deleted_at')
            ->whereNull('suspended_at')
            ->where('is_demo', false)
            ->whereNotNull('email_verified_at')
            ->where('profile_completed_at', '>', $since)
            ->where('profile_completed_at', '<=', $until)
            ->phoneVerified()
            ->opened()
            ->active()
            ->whereHas('profile', fn ($p) => $p->unmarried());
    }

    // 收信的人：開關開著、帳號正常、email 驗證過（退信的 User::routeNotificationForMail 會擋）
    public static function recipients(): Builder
    {
        return User::query()
            ->where('notify_match', true)
            ->whereNull('deleted_at')
            ->whereNull('suspended_at')
            ->where('is_active', true)
            ->where('is_demo', false)
            ->whereNotNull('email_verified_at')
            ->whereHas('profile');
    }

    // 某位會員的新朋友：在這批新會員裡、他上次通知之後開通、符合他的交友條件、彼此沒有封鎖
    public static function matchesFor(User $u, array $newIds, Carbon $since, Carbon $until): Builder
    {
        return User::query()
            ->whereIn('id', $newIds)
            ->whereKeyNot($u->id)
            ->whereNotIn('id', $u->blockRelatedIds())
            ->where('profile_completed_at', '>', $since)
            ->where('profile_completed_at', '<=', $until)
            ->whereHas('profile', fn ($p) => $p->matchesPreferences($u->profile));
    }
}
