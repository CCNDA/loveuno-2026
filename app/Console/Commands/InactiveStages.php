<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\InactiveReminder;
use App\Notifications\InactiveStagesSummary;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// 久未登入三段（接舊站 /etc/crontab 的 check_login_status、clean_6month_check_status、check_mail_queue 三支；
// 熊叔叔 2026-12-07 TG 甲：新版接久未登入這組，新站取代舊站那天才打開；Asana 1221086075491638）。
// 規則照舊站 fix/inactive-login-stages（熊叔叔 2026-12-17 TG 甲，Asana 1221584244326533）：
//   半年（180～364 天沒登入）：寄提醒信。要檔案開著（舊站 complete1 = 1）
//   一年（365～729 天）：別人搜尋不到（legacy_dormant_hidden）＋寄提醒信。要檔案開著
//   兩年（730 天以上）：別人搜尋不到。**不寄信**（12/17 暫停，另議）。舊站是退回未認證；新版照 12/7 甲「重新登入就自動恢復」，只藏起來
// 每天上限 半年 7／一年 10／兩年 33（舊站分批寄，避免一次大量寄信傷寄件信譽）。
// 預設關閉（LOVEUNO_INACTIVE_STAGES_ENABLED）：公測期間新舊站並行，兩邊都跑會重複寄信。
// 回來登入過的人段數歸零（舊站 clean_6month_check_status）；藏起來的人登入就重新出現（User::markLoggedIn）。
class InactiveStages extends Command
{
    protected $signature = 'members:inactive-stages {--dry-run : 只列出會處理誰，不改資料、不寄信（設定沒開也能看）}';

    protected $description = '久未登入三段：半年寄信、一年寄信並藏起來、兩年藏起來（預設關閉）';

    public const HALF = 1;

    public const YEAR = 2;

    public const TWO_YEARS = 3;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! config('loveuno.inactive_stages.enabled') && ! $dry) {
            $this->info('久未登入排程沒開（LOVEUNO_INACTIVE_STAGES_ENABLED），不處理。');

            return 0;
        }

        $now = now();
        $reset = $dry ? 0 : self::resetReturned();

        $done = [];
        foreach ([self::TWO_YEARS, self::YEAR, self::HALF] as $stage) {
            $users = self::candidates($stage, $now)->get();
            $ids = [];
            foreach ($users as $u) {
                // 只算真的領到的：別的行程先領走的人不寄、也不列進摘要（小鹿 12/20 跨模型審查）
                if ($dry || self::apply($u, $stage, $now)) {
                    $ids[] = $u->id;
                }
            }
            $done[$stage] = $ids;
            $this->info(sprintf('%s第 %d 段：%d 人 %s', $dry ? '（試跑）' : '', $stage, count($done[$stage]), implode(',', $done[$stage])));
        }
        $this->info("回來登入過、段數歸零：{$reset} 人");

        if (! $dry && (array_sum(array_map('count', $done)) > 0 || $reset > 0)) {
            Notification::route('mail', config('loveuno.contact_email'))->notify(new InactiveStagesSummary($done, $reset, $now));
        }

        return 0;
    }

    // 段數記下之後又登入過的：歸零，下次再久未登入重新從半年算起
    public static function resetReturned(): int
    {
        return User::where('inactive_stage', '>', 0)
            ->whereColumn('last_login_at', '>', 'inactive_stage_at')
            ->update(['inactive_stage' => 0, 'inactive_stage_at' => null]);
    }

    // 時間窗照舊站 inactive_window：以日為單位，前後段不重疊
    public static function window(int $stage, Carbon $now): array
    {
        return match ($stage) {
            self::TWO_YEARS => [null, $now->copy()->subDays(730)->endOfDay()],
            self::YEAR => [$now->copy()->subDays(729)->startOfDay(), $now->copy()->subDays(365)->endOfDay()],
            self::HALF => [$now->copy()->subDays(364)->startOfDay(), $now->copy()->subDays(180)->endOfDay()],
        };
    }

    public static function candidates(int $stage, Carbon $now): Builder
    {
        $q = self::eligible($stage, $now);

        // 一年那段舊站是最近的先（login_date DESC），其他舊的先
        $q->orderBy('last_login_at', $stage === self::YEAR ? 'desc' : 'asc')->orderBy('id');

        return $q->limit(max(0, (int) config("loveuno.inactive_stages.limits.{$stage}", 0)));
    }

    // 這一段的資格條件（不含排序、每天上限）。candidates() 拿它挑人，apply() 領取時也用同一組條件再核一次：
    // 查完名單到真的寄之間，會員可能剛好登入、被停權、被刪（小鹿 12/20 跨模型審查第二輪）
    public static function eligible(int $stage, Carbon $now): Builder
    {
        [$from, $to] = self::window($stage, $now);
        $q = User::query()
            ->whereNull('deleted_at')
            ->whereNull('suspended_at')
            ->where('is_active', true)
            ->where('is_admin', false)        // 管理員不關（舊站 INACTIVE_ADMIN_MAX_ID）
            ->where('is_super_admin', false)
            ->where('is_demo', false)
            ->whereNotNull('last_login_at')   // 沒有登入紀錄的不算（舊站 INACTIVE_KNOWN_LOGIN）
            ->where('inactive_stage', '<', $stage)
            ->where('last_login_at', '<=', $to);
        if ($from !== null) {
            $q->where('last_login_at', '>=', $from);
        }
        if ($stage !== self::TWO_YEARS) {
            // 半年、一年只處理檔案開著、別人看得到的（舊站 complete1 = 1）
            $q->where('legacy_dormant_hidden', false)->where('legacy_profile_hidden', false);
        }

        return $q;
    }

    // 先改資料再寄信：信寄失敗不會明天又寄一次。
    // 改資料用一句帶條件的 UPDATE 領取（段數還比這段小才改）：兩支同時跑、都查到同一個人時，
    // 只有一支改得到（影響 1 列），另一支影響 0 列就不寄（小鹿 12/20 跨模型審查：候選查詢和更新之間不是原子的）。
    // 回傳 true＝這次領到、有處理。
    public static function apply(User $u, int $stage, Carbon $now): bool
    {
        $fill = ['inactive_stage' => $stage, 'inactive_stage_at' => $now];
        if ($stage >= self::YEAR) {
            $fill['legacy_dormant_hidden'] = true;
        }
        // 一句 UPDATE 同時核對資格（最後登入時間還在這段的時間窗、沒停權沒刪、段數還比這段小）：
        // 會員在查名單之後登入了，這裡就影響 0 列，不寄、也不藏
        $claimed = self::eligible($stage, $now)->whereKey($u->getKey())->update($fill);
        if ($claimed !== 1) {
            return false;
        }
        $u->forceFill($fill)->syncOriginal();

        if ($stage === self::TWO_YEARS) {
            return true; // 兩年不寄信（熊叔叔 2026-12-17 暫停，另議）
        }
        try {
            $u->notify(new InactiveReminder($stage));
        } catch (\Throwable $e) {
            Log::warning('members:inactive-stages 寄信失敗', ['user_id' => $u->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }

        return true;
    }
}
