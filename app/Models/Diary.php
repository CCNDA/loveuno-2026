<?php

namespace App\Models;

use Database\Factories\DiaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// user_id 不在 Fillable：作者只能由程式指定（$user->diaries()->create()），表單帶不進來。
// image_* 也不在 Fillable：只有上傳流程（DiaryWriteController）用 forceFill 設定。
#[Fillable(['title', 'body', 'visibility', 'is_prayer', 'published_on'])]
class Diary extends Model
{
    /** @use HasFactory<DiaryFactory> */
    use HasFactory;

    /** 標題欄位的實際字元上限（12/24 標題也能放表情：一個表情代碼最長 24 字元、畫面上算 1 字；150 字全放表情也裝得下）。
     *  畫面上的字數上限還是 150（App\Rules\LuMax）。 */
    public const TITLE_MAX_CHARS = 4000;

    protected function casts(): array
    {
        return [
            'hidden_at' => 'datetime',
            'published_on' => 'date',
            'user_id' => 'integer',
            'is_prayer' => 'boolean',
            'image_updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prayers(): HasMany
    {
        return $this->hasMany(DiaryPrayer::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(DiaryComment::class);
    }

    // 列表用：禱告人數、留言數、我有沒有按過「為你禱告」。
    // 留言數不算跟我有封鎖關係的人（內頁也不顯示），兩邊數字要一樣
    public function scopeWithInteractions(Builder $query, User $viewer): Builder
    {
        return $query->withCount(self::interactionCounts($viewer))
            ->withExists(self::prayedByMe($viewer));
    }

    // 內頁用：已經拿到這篇了，補上同樣的三個數
    public function loadInteractions(User $viewer): static
    {
        return $this->loadCount(self::interactionCounts($viewer))->loadExists(self::prayedByMe($viewer));
    }

    private static function interactionCounts(User $viewer): array
    {
        return ['prayers', 'comments' => fn (Builder $q) => $q->shownTo($viewer)->whereNotIn('user_id', $viewer->blockRelatedIds())->whereHas('user', fn ($u) => $u->active()),
            // 作者在自己的日記上看到的人數：跟「誰按了」的名單同一個算法，兩邊數字才對得上（小布 2026-12-05）。別人看的照舊是 prayers_count
            'prayers as amens_count' => fn (Builder $q) => self::amensSeenBy($q, $viewer)];
    }

    // 作者看得到的「誰按了阿們」：不含作者自己（以前替自己按的留在資料裡，只是不列、不算）、停用的帳號、跟作者有封鎖關係的
    public static function amensSeenBy($query, User $owner)
    {
        return $query->where('user_id', '!=', $owner->id)->whereNotIn('user_id', $owner->blockRelatedIds())
            ->whereHas('user', fn ($u) => $u->active());
    }

    private static function prayedByMe(User $viewer): array
    {
        return ['prayers as prayed_by_me' => fn (Builder $q) => $q->where('user_id', $viewer->id)];
    }

    // 看得到的日記：公開的，加上自己的（含不公開）
    // D-03：被管理者隱藏的，只有作者自己看得到（畫面有標示）；別人當作不存在
    public function scopeVisibleTo(Builder $query, User $viewer): Builder
    {
        return $query->where(function (Builder $q) use ($viewer) {
            $q->where(fn (Builder $p) => $p->where('visibility', 'public')->whereNull('hidden_at'))
                ->orWhere('user_id', $viewer->id);
        });
    }

    public function isVisibleTo(User $viewer): bool
    {
        return ($this->visibility === 'public' && $this->hidden_at === null) || $this->isOwnedBy($viewer);
    }

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    // 看得到、也沒有封鎖關係：才能看內容、禱告、留言
    public function isReachableBy(User $viewer): bool
    {
        return $this->isVisibleTo($viewer) && ! $viewer->blockedEitherWay($this->user)
            && ($this->user->isVisibleToOthers() || $this->isOwnedBy($viewer)); // 暫停的帳號（含久未登入關閉）的日記別人看不到
    }

    // 熊叔叔 2026-11-05「非朋友不能留言」：作者本人、作者的朋友（好友等級 1 以上）才能留言
    public function commentableBy(User $viewer): bool
    {
        return $this->isReachableBy($viewer) && ($this->isOwnedBy($viewer) || $viewer->friendLevelWith($this->user) >= 1);
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    // 附圖不用審核（熊叔叔 10/29「1B」）：看得到這篇日記的人就看得到照片
    public function imageVisibleTo(User $viewer): bool
    {
        return (bool) $this->image_path && $this->isReachableBy($viewer);
    }
}
