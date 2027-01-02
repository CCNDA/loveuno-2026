<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'email', 'password', 'legacy_id', 'is_demo'])]
#[Hidden(['password', 'remember_token', 'phone', 'phone_pending', 'phone_code_hash'])]
// MustVerifyEmail：新註冊的會員要先驗證 email 才能看會員頁（verified middleware）
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // 跟資料庫的預設值一樣：剛 create、還沒重新讀過的物件也有這些值（不然 is_active 會是 null，被當成暫停）
    protected $attributes = [
        'is_active' => true,
        'notify_email' => true,
        'font_size' => 'medium',
        'font_family' => 'system',
        'script' => 'hant',
        'legacy_dormant' => false,
        'legacy_dormant_hidden' => false,
        'legacy_profile_hidden' => false,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_bounced_at' => 'datetime', // 退信（信箱寄不到）：有值就停寄通知，登入後請他重新驗證或改信箱
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime', // 會員自己換密碼（會員中心、忘記密碼）；登入重算雜湊不算（2026_12_24_000001）
            'phone_verified_at' => 'datetime',
            'profile_completed_at' => 'datetime', // 個人資料填完＝開通（App\Support\Onboarding；2026-12-21）
            'phone_manual_at' => 'datetime', // 管理員手動通過手機認證的時間
            'legacy_status' => 'integer',
            'legacy_dormant' => 'boolean', // 舊站「兩年沒登入關閉」（status=-1 且 complete1=-1），不是封鎖（2026_12_07_000001）
            'legacy_dormant_hidden' => 'boolean', // 久未登入關閉、還沒回來登入：別人看不到（跟舊站一樣），本人登入就清掉
            'legacy_profile_hidden' => 'boolean', // 舊站交友檔案沒完成或本人關閉（complete1 < 1）：別人看不到，照舊站同步（2026_12_12_000001）
            'legacy_profile_state' => 'integer',
            'legacy_profile_opened_at' => 'datetime',
            'phone_code_expires_at' => 'datetime',
            'phone_code_attempts' => 'integer',
            'password' => 'hashed',
            'is_demo' => 'boolean',
            'is_admin' => 'boolean',
            'is_super_admin' => 'boolean', // 最高管理員：可以在後台設定誰是管理員
            'points' => 'integer',
            'notify_email' => 'boolean',
            'is_active' => 'boolean',
            'deleted_at' => 'datetime',
            'beta_invited_at' => 'datetime', // 公測邀請名單（2026_11_20_000001）
            'suspended_at' => 'datetime', // 停權：舊站搬來的（2026_10_30_000029）或後台停權（2026_11_02_000001），哪個先跑就由哪個建欄位
            'suspend_prev_active' => 'boolean',
        ];
    }

    // 上次同步時舊站是「封鎖／停用」中（不算兩年沒登入關閉）。公測期間新舊站並行時，
    // 只有這種要照舊站停、等舊站解除；兩年沒登入關閉的人在新版照常登入（熊叔叔 2026-12-07 TG 甲）
    public function legacyBlocked(): bool
    {
        return $this->legacy_id !== null && (int) $this->legacy_status < 0 && ! $this->legacy_dormant;
    }

    // 停用（帳號有問題）中：熊叔叔 12/1。停權（suspended_at）分 hold／ban 兩種，欄位是 null 的舊資料當 ban
    public function isOnHold(): bool
    {
        return $this->suspended_at !== null && $this->suspend_kind === 'hold';
    }

    // 別人看得到的會員：沒暫停、沒註銷（註銷的 is_active 也是 false）。暫停／註銷要擋的地方都用這個，免得漏掉
    // 管理員權限的說法（後台列表、會員頁、user:admin 指令共用）
    public function roleLabel(): string
    {
        return $this->is_super_admin ? '最高管理員' : ($this->is_admin ? '管理員' : '一般會員');
    }

    // 退信：信箱寄不到（硬退）。把 email 改回「未驗證」，登入後就會被帶到驗證頁（verified middleware）；
    // 有值的時候除了驗證信以外的信都不寄（routeNotificationForMail）。重新驗證或改信箱後清掉。
    public function markEmailBounced(string $reason): void
    {
        $this->forceFill([
            'email_bounced_at' => now(),
            'email_bounce_reason' => mb_substr(trim($reason), 0, 200),
            'email_verified_at' => null,
        ])->save();
    }

    public function clearEmailBounce(): void
    {
        if ($this->email_bounced_at) {
            $this->forceFill(['email_bounced_at' => null, 'email_bounce_reason' => ''])->save();
        }
    }

    // 退信中只寄驗證信（讓他能重新驗證），其他通知（禮物、紙條、審核結果…）一律不寄：寄了也是退，還會傷到寄件信譽
    public function routeNotificationForMail($notification = null): ?string
    {
        if ($this->email_bounced_at && ! $notification instanceof \Illuminate\Auth\Notifications\VerifyEmail) {
            return null;
        }

        return $this->email;
    }

    // 別人看得到的會員（列表、推薦、日記牆、留言…都用這個）。
    // 舊站兩年沒登入關閉、還沒回新版登入的（legacy_dormant_hidden）也不列：舊站 complete1=-1 一樣搜尋不到、個人頁打不開（熊叔叔 2026-12-07 TG 甲）
    // 舊站交友檔案沒完成或本人關閉的（legacy_profile_hidden）也不列：舊站只列 complete1 = 1（熊叔叔 2026-12-12 TG 甲）
    public function scopeActive(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where('is_active', true)->where('legacy_dormant_hidden', false)->where('legacy_profile_hidden', false);
    }

    // 單一會員版的 scopeActive：別人看不看得到他（本人、管理員另外判斷）
    public function isVisibleToOthers(): bool
    {
        return (bool) $this->is_active && ! $this->legacy_dormant_hidden && ! $this->legacy_profile_hidden;
    }

    // 登入成功（Illuminate\Auth\Events\Login：帳密登入和「記住我」cookie 自動登入都會觸發，AppServiceProvider 掛的）：
    // 記最後登入時間；久未登入關閉的人回來了就重新出現（熊叔叔 2026-12-07 TG 甲「重新登入就自動恢復」的最小版），
    // 但信箱要是驗證過的：還沒驗證的繼續藏著，驗證好才出現（下面 booted）。
    // 停權／註銷／公測名單外的：密碼對也會觸發這個事件，接著就被登出，不算登入
    public function markLoggedIn(): void
    {
        if ($this->suspended_at !== null || $this->deleted_at !== null || \App\Http\Middleware\LogoutNotInvited::blocks($this)) {
            return;
        }
        $set = ['last_login_at' => now()];
        $away = $this->awayTooLong();
        $reverify = $away && $this->email_verified_at !== null; // 信箱本來就沒驗證的（例如退信過）不用再寄，登入後本來就會被帶去驗證
        if ($away) {
            $set += ['email_verified_at' => null, 'legacy_dormant_hidden' => true]; // 不管信箱原本驗證過沒有都先藏起來，驗證好才出現；這個記號也讓驗證頁知道他是久未登入回來的
        } elseif ($this->email_verified_at !== null) {
            $set['legacy_dormant_hidden'] = false;
        }
        $this->forceFill($set)->save();
        if ($reverify && $this->email_bounced_at === null) { // 已知收不到信的不寄，驗證頁會請他換信箱
            defer(fn () => rescue(fn () => $this->sendEmailVerificationNotification())); // 回應後才寄；寄不出去不擋登入，驗證頁可以重寄
        }
    }

    // 信箱驗證好了（點驗證信、換信箱的確認信、忘記密碼的信都算）：久未登入藏起來的人重新出現
    protected static function booted(): void
    {
        static::updating(function (User $u) {
            if ($u->isDirty('email_verified_at') && $u->email_verified_at !== null && $u->getOriginal('email_verified_at') === null && ! $u->isDirty('legacy_dormant_hidden')) {
                $u->legacy_dormant_hidden = false;
            }
        });
    }

    public const REVERIFY_YEARS = 2;

    // 兩年沒登入的人回來，要重新確認信箱還是他的（熊叔叔 2027-01-02 TG「兩年未登入的要重新認證電郵」）。
    // 剛剛（一天內）用「忘記密碼」從信裡設過新密碼的，已經證明收得到信，不用再驗；更早以前換的密碼不算數。
    // 管理員、協會帳號不受影響。
    private function awayTooLong(): bool
    {
        if ($this->is_admin || \App\Support\Onboarding::isWelcomeSender($this)) {
            return false;
        }
        $last = $this->last_login_at;
        if ($last === null ? $this->legacy_id === null : $last->gte(now()->subYearsNoOverflow(self::REVERIFY_YEARS))) {
            return false; // 從來沒登入過的：新註冊的不算，舊站搬來的算很久沒登入
        }

        return $this->password_changed_at === null || $this->password_changed_at->lt(now()->subDay());
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(Verification::class);
    }

    // 通過的身份認證（職業、身分證明、教會週報）：[kind => Verification]
    public function approvedVerifications(): \Illuminate\Support\Collection
    {
        return $this->verifications->where('status', 'approved')->keyBy('kind');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function diaries(): HasMany
    {
        return $this->hasMany(Diary::class);
    }

    // 跟我有封鎖關係的人（我封鎖的＋封鎖我的）。
    // 快取放在「這一個請求」上（每個頭像都會問一次，不快取會變成很多次查詢）；
    // 不放在 model 物件上，因為同一個物件跨請求（例如測試）時會拿到舊的名單。
    public function blockRelatedIds(): array
    {
        $key = 'block_ids:' . $this->id;
        $attrs = request()->attributes;
        if (! $attrs->has($key)) {
            $mine = DB::table('blocks')->where('blocker_id', $this->id)->pluck('blocked_id')->map(fn ($v) => (int) $v)->all();
            $theirs = DB::table('blocks')->where('blocked_id', $this->id)->pluck('blocker_id')->map(fn ($v) => (int) $v)->all();
            $attrs->set($key, ['mine' => $mine, 'theirs' => $theirs]);
        }
        $v = $attrs->get($key);

        return array_values(array_unique(array_merge($v['mine'], $v['theirs'])));
    }

    // 封鎖我的人（我看不到他們；他們封鎖前寄給我的紙條，我也打不開）
    public function blockedByIds(): array
    {
        $this->blockRelatedIds();

        return request()->attributes->get('block_ids:' . $this->id)['theirs'];
    }

    public function hasBlocked(User $other): bool
    {
        $this->blockRelatedIds(); // 確保快取有值

        return in_array((int) $other->id, request()->attributes->get('block_ids:' . $this->id)['mine'], true);
    }

    public function blockedEitherWay(User $other): bool
    {
        return in_array((int) $other->id, $this->blockRelatedIds(), true);
    }

    // 我的好友等級：[對方 id => 1～3]。跟封鎖名單一樣快取在「這一個請求」上（會員列表每張卡片都會問）
    public function friendLevels(): array
    {
        $key = 'friend_levels:' . $this->id;
        $attrs = request()->attributes;
        if (! $attrs->has($key)) {
            $map = [];
            foreach (Friendship::where('user_id', $this->id)->orWhere('friend_id', $this->id)->get() as $f) {
                $map[$f->otherThan($this)] = $f->level;
            }
            $attrs->set($key, $map);
        }

        return $attrs->get($key);
    }

    // 0＝路人甲（Friendship::LEVELS）
    public function friendLevelWith(User $other): int
    {
        return $this->friendLevels()[(int) $other->id] ?? 0;
    }

    public static function forgetFriendLevels(User ...$users): void
    {
        foreach ($users as $u) {
            request()->attributes->remove('friend_levels:' . $u->id);
        }
    }

    // 手機認證還在 12 個月內（熊叔叔 10/29「2b照舊站」）
    // 這位會員的檔案頁 $viewer 打得開嗎（MemberController::show 的條件：暫停／註銷／久未登入關閉、沒驗 email、沒手機認證或過期 → 別人看是 404）。
    // 2026-12-15 網友回報 #5～#7：禮物、紙條上點名字出現 Page Not Found；熊叔叔 TG 選乙「維持看不到，但不放連結、改寫對方尚未完成認證」。
    // 只看欄位、不查資料庫（列表上每個名字都會叫）；封鎖另外處理（封鎖的人本來就不會出現在這些列表）。
    public function profileOpenTo(?User $viewer): bool
    {
        if ($viewer && ($viewer->is($this) || $viewer->is_admin)) {
            return true;
        }
        if ($this->isOnHold() && $this->deleted_at === null && $this->hasVerifiedEmail()) {
            return true; // 停用中：打得開，看到「帳號有問題停用」那一句
        }

        return $this->isVisibleToOthers() && $this->hasVerifiedEmail() && $this->hasValidPhone() && $this->isOpened();
    }

    // 打不開的原因是「還沒完成 email／手機認證、或還沒開通」（不是暫停、註銷）：名字旁邊才寫「尚未完成認證」
    public function profileClosedForVerification(): bool
    {
        return $this->isVisibleToOthers() && (! $this->hasVerifiedEmail() || ! $this->hasValidPhone() || ! $this->isOpened());
    }

    // 帳號開通了（個人資料和自我介紹填齊；上線前的帳號 migration 都補了）。管理員不用開通。
    // 熊叔叔 12/21 TG 甲：沒開通的不出現在別人的名單、別人點不開
    public function isOpened(): bool
    {
        return $this->profile_completed_at !== null || (bool) $this->is_admin;
    }

    public function scopeOpened(\Illuminate\Database\Eloquent\Builder $q): void
    {
        $q->where(fn ($w) => $w->whereNotNull('profile_completed_at')->orWhere('is_admin', true));
    }

    public function hasValidPhone(): bool
    {
        return $this->phone_verified_at !== null && $this->phone_verified_at->gte(\App\Support\Phone::cutoff());
    }

    // 列給別人看的會員：手機認證還在 12 個月內
    public function scopePhoneVerified(\Illuminate\Database\Eloquent\Builder $q): void
    {
        $q->whereNotNull('phone_verified_at')->where('phone_verified_at', '>=', \App\Support\Phone::cutoff());
    }
}
