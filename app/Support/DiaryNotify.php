<?php

namespace App\Support;

use App\Models\Diary;
use App\Models\DiaryAmenNotice;
use App\Models\User;
use App\Notifications\NewActivity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// 日記被按阿們／為你禱告、被留言：通知作者（熊叔叔 2026-12-01「有人按阿門，沒有通知，如果有留言應該也要通知」；
// 12/2 按鈕甲「要（照舊站，可以在設定關掉）」；Asana 1221054475708807）。
// ・通知鈴：阿們寫進 diary_amen_notices；留言本來就由 Notifications::for 從 diary_comments 算
// ・Email：作者帳號設定「Email 通知」打開才寄（跟紙條、禮物、約會同一個開關、同一封 NewActivity，信裡不放暱稱和內容）
// 不通知：自己的日記、取消阿們、跟作者有封鎖關係（任一方向）、作者帳號別人看不到（暫停、久未登入關閉）。
class DiaryNotify
{
    // 同一篇日記這段時間內好幾個人按阿們，併成一則通知、只寄第一封信
    public const AMEN_MERGE_MINUTES = 30;

    // diary_amen_notices 保留天數（routes/console.php 的 diaries:prune-amen-notices 每天清）
    public const AMEN_KEEP_DAYS = 90;

    public static function amen(Diary $diary, User $actor): void
    {
        $author = $diary->user;
        if (! self::shouldNotify($diary, $actor, $author)) {
            return;
        }

        $isNew = DB::transaction(function () use ($diary, $actor, $author) {
            // 先鎖這篇日記那一列：兩個人同時按阿們時，第二個要等第一個寫完，才不會兩邊都「沒有 open 那筆」→ 各建一筆、各寄一封
            //（小布 12/12 審查提醒 1；原本只鎖 $open，那筆還不存在時什麼都沒鎖到）
            Diary::whereKey($diary->id)->lockForUpdate()->first();
            // 同一個人在同一篇按過、取消、又按：已經通知過就不再通知（不管隔多久）
            if (DiaryAmenNotice::where('diary_id', $diary->id)->whereJsonContains('actor_ids', (int) $actor->id)->exists()) {
                return null;
            }
            // 這裡不再 lockForUpdate：上面已經鎖住日記那一列，同一篇的通知只會一個一個寫，不用再鎖。
            // 原本加的 FOR UPDATE 在「還沒有通知」時鎖的是索引空隙（gap lock），同一人同一瞬間對兩篇不同日記按阿們，
            // 兩邊都鎖住同一段空隙、再各自 INSERT → 1213 deadlock，其中一位作者收不到通知
            //（上線前檢測表 2-29 附帶發現：40 個阿們只寫 35 筆；tools/race/amen_notice_race.php 可重現）
            $open = DiaryAmenNotice::where('diary_id', $diary->id)
                ->where('created_at', '>=', now()->subMinutes(self::AMEN_MERGE_MINUTES))
                ->latest('id')->first();
            if ($open) {
                $open->actor_ids = array_values(array_unique([...$open->actor_ids, (int) $actor->id]));
                $open->updated_at = now();
                $open->save();

                return false;
            }
            DiaryAmenNotice::create(['diary_id' => $diary->id, 'user_id' => $author->id, 'actor_ids' => [(int) $actor->id]]);

            return true;
        }, 3); // 還是遇到 deadlock／序列化失敗（例如每天清通知的排程同時在刪）就整段重來，最多 3 次

        if ($isNew && $author->notify_email) { // 回應送出後才寄，不拖慢按鈕
            $what = $diary->is_prayer ? '代禱事項的新「為你禱告」' : '心情日記的新「阿們」';
            defer(fn () => $author->notify(new NewActivity($what, route('diaries.show', $diary))));
        }
    }

    // 留言也併：同一篇日記從寄出那封起 30 分鐘內的其他留言不再寄（熊叔叔 12/12 TG 按「甲 留言也 30 分鐘併一封」；
    // 舊站每則都寄）。通知鈴不用另外寫，Notifications::for 直接列每一則留言。
    // 用快取記「這篇剛寄過」：Cache::add 只有第一個會成功（公測站 CACHE_STORE=database，有唯一鍵擋並發），30 分鐘後自己過期；
    // 快取被清掉頂多多寄一封，不會漏寄。
    public static function comment(Diary $diary, User $actor): void
    {
        $author = $diary->user;
        if (! self::shouldNotify($diary, $actor, $author) || ! $author->notify_email) {
            return;
        }
        if (! Cache::add('diary-comment-mail:' . $diary->id, 1, now()->addMinutes(self::AMEN_MERGE_MINUTES))) {
            return;
        }
        $what = $diary->is_prayer ? '一則代禱事項的新留言' : '一則心情日記的新留言';
        defer(fn () => $author->notify(new NewActivity($what, route('diaries.show', $diary) . '#comments-title')));
    }

    private static function shouldNotify(Diary $diary, User $actor, ?User $author): bool
    {
        return $author !== null
            && ! $diary->isOwnedBy($actor)
            && ! $actor->blockedEitherWay($author)
            && $author->isVisibleToOthers();
    }
}
