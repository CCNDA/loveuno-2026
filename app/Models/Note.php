<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

// 傳紙條。寄件人／收件人只能由程式指定，不在 Fillable。
// 討論串（熊叔叔 2026-12-02）：thread_id 指向主題那一張，主題自己指向自己；回覆的 thread_id 由程式指定。
#[Fillable(['body', 'title'])]
class Note extends Model
{
    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'sender_deleted_at' => 'datetime',
            'recipient_deleted_at' => 'datetime',
            'sender_id' => 'integer',
            'recipient_id' => 'integer',
            'thread_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // 沒有指定主題的＝新主題：存好以後指向自己（要先有 id 才填得了）
        static::created(function (Note $n) {
            if ($n->thread_id === null) {
                $n->thread_id = $n->id;
                $n->saveQuietly();
            }
        });
    }

    // 舊站搬來的紙條歸串（整批寫入不會經過上面的 created，所以搬完要叫這一支；只填還是空的，可重跑）：
    // 留言（guestbook）是主題；同一個 legacy_id、而且是同一對人的回覆（guestbook_reply）掛在它下面；
    // 找不到留言、或編號一樣但不是同一對人的回覆自己當主題（不然會掛到別人的主題下，清單露出別人主題的標題；小布 2026-12-02 複測）。
    // 熊叔叔 12/2「舊的可以歸，一則留言只會有一則回應」。
    public static function assignLegacyThreads(): void
    {
        DB::update("UPDATE notes SET thread_id = id WHERE thread_id IS NULL AND legacy_source = 'guestbook'");
        DB::update("UPDATE notes r JOIN notes g ON g.legacy_source = 'guestbook' AND g.legacy_id = r.legacy_id"
            . ' AND ((r.sender_id = g.sender_id AND r.recipient_id = g.recipient_id) OR (r.sender_id = g.recipient_id AND r.recipient_id = g.sender_id))'
            . ' SET r.thread_id = g.id'
            . " WHERE r.thread_id IS NULL AND r.legacy_source = 'guestbook_reply'");
        DB::update("UPDATE notes SET thread_id = id WHERE thread_id IS NULL AND legacy_source = 'guestbook_reply'");
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    // 兩個人之間的所有紙條（不管誰寄給誰）
    public function scopeBetween(Builder $q, User $a, User $b): Builder
    {
        // 整組包在一個括號裡，後面再接其他條件才不會被 OR 吃掉
        return $q->where(function ($outer) use ($a, $b) {
            $outer->where(function ($w) use ($a, $b) {
                $w->where('sender_id', $a->id)->where('recipient_id', $b->id);
            })->orWhere(function ($w) use ($a, $b) {
                $w->where('sender_id', $b->id)->where('recipient_id', $a->id);
            });
        });
    }

    // 我看得到的：我寄的（我沒刪）＋寄給我的（我沒刪）。熊叔叔 11/6：清單可以勾選刪除，只刪自己這邊
    public function scopeVisibleTo(Builder $q, User $me): Builder
    {
        return $q->where(function ($w) use ($me) {
            $w->where(fn ($s) => $s->where('sender_id', $me->id)->whereNull('sender_deleted_at'))
                ->orWhere(fn ($r) => $r->where('recipient_id', $me->id)->whereNull('recipient_deleted_at'));
        });
    }

    // 顯示用的標題：有寫就用；舊紙條沒有標題，用內文前 20 字
    public function displayTitle(): string
    {
        $t = trim((string) $this->title);

        // 不用 Str::limit：它算顯示寬度，中文一字算 2，只會剩 10 字
        $b = trim(preg_replace('/\s+/u', ' ', \App\Support\LuEmoji::plain($this->body)));

        return $t !== '' ? $t : (mb_strlen($b) > 20 ? mb_substr($b, 0, 20) . '…' : $b);
    }

    public static function unreadCountFor(User $user): int
    {
        return static::where('recipient_id', $user->id)->whereNull('read_at')->whereNull('recipient_deleted_at')
            ->whereNotIn('sender_id', $user->blockedByIds())
            ->count();
    }
}
