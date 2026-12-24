<?php

namespace App\Http\Controllers;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryPrayer;
use App\Support\DiaryNotify;
use App\Support\Points;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

// 心情日記牆上的互動：「為你禱告」、留言、看附圖（設計稿首頁 DiaryWall）。
// 看不到的日記（不公開、或有封鎖關係）一律 404，跟日記內頁一樣。
class DiaryInteractionController extends Controller
{
    // 按一次是「為你禱告」（代禱事項）／「阿們」（心情日記），再按一次取消
    // 熊叔叔 2026-11-24 TG 甲「心情日記也加回阿們，全部搬」：心情日記也能按（11/5 原本只有代禱事項）
    // 頁面上的 pray-inline.js 用 fetch 送（Accept: application/json）時回 JSON，當場換按鈕、不重整（熊叔叔 2026-12-02）；
    // 沒有 JS 照舊轉回原頁。
    public function pray(Request $request, Diary $diary): RedirectResponse|JsonResponse
    {
        $this->authorizeReach($request, $diary);
        $me = $request->user();
        // 自己的日記不能替自己按阿們／禱告：作者那顆是看名單的連結（熊叔叔 2026-12-05），直接送 POST 也擋（小布 2026-12-05）
        abort_if($diary->isOwnedBy($me), 403);

        // 用 model 刪：公測時留下「會員取消」的紀錄，每天從舊站搬阿們才不會又加回來
        $mine = DiaryPrayer::where('diary_id', $diary->id)->where('user_id', $me->id)->first();
        // want=on／off：頁面的 pray-inline.js 會帶「我要變成哪個狀態」，照它設定而不是切換，
        // 這樣同一個請求重送（回應途中斷線、重新整理）不會被切回去（小布 2026-12-02 審查）。沒帶 want（沒有 JS）照舊是切換。
        $want = match ($request->input('want')) {
            'on' => true,
            'off' => false,
            default => $mine === null,
        };
        $deleted = ! $want;
        if (! $want) {
            $mine?->delete();
        } elseif ($mine === null) {
            try {
                DiaryPrayer::create(['diary_id' => $diary->id, 'user_id' => $me->id]);
                Points::interact($me, 'pray', 'd' . $diary->id); // 代禱／阿們 +1，每天最多 3 次；取消再按同一篇當天不重複給（D-13）
                // 通知作者（Asana 1221054475708807）；取消阿們不通知。通知失敗只記錄，不讓按阿們本身變 500（小布 12/12 審查建議 1）
                try { DiaryNotify::amen($diary, $me); } catch (\Throwable $e) { report($e); }
            } catch (UniqueConstraintViolationException) {
                // 連按兩下、兩個請求同時進來：已經有了就好
            }
        }

        $msg = $diary->is_prayer
            ? ($deleted ? '已經取消禱告。' : '謝謝您為這篇日記禱告。')
            : ($deleted ? '已經取消阿們。' : '阿們！謝謝您的回應。');

        if ($request->expectsJson()) {
            return response()->json(['on' => ! $deleted, 'count' => $diary->prayers()->count(), 'message' => $msg]);
        }

        return $this->backToDiary($request, $diary, $msg);
    }

    public function comment(Request $request, Diary $diary): RedirectResponse
    {
        $this->authorizeReach($request, $diary);
        // 卡片上直接留言的兩個地方：心情日記牆（wall）、會員頁的心情日記分頁（member）。送出後回原來那一頁的那一張卡片
        $fromWall = in_array($request->input('from'), ['wall', 'member'], true);
        $cardUrl = $request->input('from') === 'member' ? $this->memberTabUrl($request, $diary) : $this->wallUrl($request);
        if (! $diary->commentableBy($request->user())) {
            $to = $fromWall ? $cardUrl . '#d' . $diary->id : route('diaries.show', $diary) . '#comments-title';

            return redirect()->to($to)->with('status', '只有作者的朋友可以留言。');
        }
        // 心情日記牆一頁有 10 張卡片、10 個留言框：錯誤放在這一篇自己的 error bag，才知道是哪一張
        $v = Validator::make($request->all(), [
            'body' => ['required', 'string', new \App\Rules\LuMax(500)],
        ], [], ['body' => '留言']);
        if ($v->fails()) {
            $to = $fromWall ? $cardUrl . '#d' . $diary->id : route('diaries.show', $diary) . '#comments-title';

            return redirect()->to($to)->withErrors($v, $fromWall ? 'comment' . $diary->id : 'default')->withInput();
        }

        $comment = new DiaryComment(['body' => \App\Support\LuEmoji::normalize($v->validated()['body'])]);
        $comment->forceFill(['diary_id' => $diary->id, 'user_id' => $request->user()->id])->save();
        if (! $diary->isOwnedBy($request->user())) {
            Points::interact($request->user(), 'comment', 'c' . $comment->id); // 留言 +1，每天最多 3 次；自己的日記不算（D-13）
        }
        // 通知作者（Asana 1221054475708807）；自己留的不通知。通知失敗只記錄，不讓留言本身變 500（小布 12/12）
        try { DiaryNotify::comment($diary, $request->user()); } catch (\Throwable $e) { report($e); }

        $to = $fromWall ? $cardUrl . '#d' . $diary->id : route('diaries.show', $diary) . '#comment-' . $comment->id;

        // 從心情日記牆留言：回去時讓這一張的留言展開（預設是收起的，不展開會看不到自己剛留的那則；熊叔叔 2026-12-02）
        return redirect()->to($to)->with('status', '留言送出了。')->with('comments_open', $fromWall ? $diary->id : null);
    }

    public function destroyComment(Request $request, Diary $diary, DiaryComment $comment): RedirectResponse
    {
        abort_unless($comment->diary_id === $diary->id, 404);
        $this->authorizeReach($request, $diary);
        abort_unless($comment->deletableBy($request->user()), 404);
        $comment->delete();

        return redirect()->to(route('diaries.show', $diary) . '#comments-title')->with('status', '留言刪掉了。');
    }

    public function image(Request $request, Diary $diary): Response
    {
        abort_unless($diary->imageVisibleTo($request->user()), 404);
        // ?s=m：頁面上顯示用的縮小版（長邊最多 960、不裁切，本機快取）。舊站搬來的附圖是 R2 上的原圖，
        // 心情日記牆一頁十幾張整張傳很慢（Asana 1220767466375779）。權限檢查同一套；不帶 s 是原圖（點開看大圖）。
        $img = $request->query('s') === 'm'
            ? \App\Support\PhotoStore::thumb($diary->image_path, 960, false)
            : \App\Support\PhotoStore::read($diary->image_path);
        abort_unless($img !== null, 404);

        return response($img['bytes'], 200, [
            'Content-Type' => $img['type'],
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeReach(Request $request, Diary $diary): void
    {
        abort_unless($diary->isReachableBy($request->user()), 404);
    }

    // 從心情日記牆、日記列表、日記內頁按的，都回到原來那一頁的那一篇。
    // 不用 Referer（可以被帶成外站），也不用 session 的上一頁（頁面上的頭像、附圖也是 GET，會把它蓋掉），
    // 改由表單帶 from＝wall／list（＋page）／show，只認這三種。
    private function backToDiary(Request $request, Diary $diary, string $status): RedirectResponse
    {
        $page = max(1, (int) $request->input('page', 1));
        $url = match ($request->input('from')) {
            'wall' => $this->wallUrl($request),
            'member' => $this->memberTabUrl($request, $diary),
            'list' => route('diaries.index', ['mine' => 1] + ($page > 1 ? ['page' => $page] : [])),
            default => route('diaries.show', $diary),
        };

        return redirect()->to($url . '#d' . $diary->id)->with('status', $status);
    }

    // route('home') 是「https://網域」沒有結尾的 /，補上才是「/#d1」。
    // 動態牆的篩選（只看朋友、哪一種）由表單帶 wall_scope／wall_kind，只認白名單裡的值
    // 會員頁的心情日記分頁（第幾頁由表單的 page 帶）。會員是這篇日記的作者，不從表單收，所以帶不到別的地方去。
    private function memberTabUrl(Request $request, Diary $diary): string
    {
        $page = max(1, (int) $request->input('page', 1));

        return route('members.show', ['user' => $diary->user_id, 'tab' => 'diary'] + ($page > 1 ? ['page' => $page] : []));
    }

    private function wallUrl(Request $request): string
    {
        $q = array_filter([
            'scope' => $request->input('wall_scope') === 'friends' ? 'friends' : null,
            'kind' => in_array($request->input('wall_kind'), ['diary', 'prayer'], true) ? $request->input('wall_kind') : null,
        ]);

        return rtrim(route('home'), '/') . '/' . ($q ? '?' . http_build_query($q) : '');
    }
}
