<?php

namespace App\Http\Controllers;

use App\Models\AlbumPhoto;
use App\Models\Gift;
use App\Models\Profile;
use App\Models\User;
use App\Support\Points;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberController extends Controller
{
    // 認識朋友：照會員自己在「會員中心 → 交友條件」設的對象列出來，另外只能用暱稱找（熊叔叔 11/4 TG：
    // 「認識朋友那邊應該不提供搜尋，頂多搜尋名字，列表應該是他設定的對象」按「留名字搜尋」；
    // 「如果沒有合適的對象，請他回去更改交友條件」）。0.31.0 的條件搜尋（D-01）拿掉。
    // 年齡照會員填的數字、不放寬（12/1 起），見 Profile::preferenceFilter。
    // 還沒設交友條件：不列任何人、也不給暱稱搜尋，先請他去設定（熊叔叔 11/4 TG 按「1先請他設定＋2只在條件裡」）。
    // 「設過」＝按過交友條件的存檔（preferences_saved_at），四項都選「不限」也算設了、列全部——交友條件頁寫「沒填的就是不限」。
    // 舊資料沒有存檔時間，但條件有填的也算設了。
    public function index(Request $request): View
    {
        $filters = $request->validate(['name' => ['nullable', 'string', 'max:20']], [], ['name' => '暱稱']);
        $me = $request->user();
        // 11/5 起性別會照個人資料自動配異性，所以不能再用 preferenceFilter() 判斷「有沒有設」，改看會員自己填的欄位
        if (! $me->profile?->preferences_saved_at && ! $me->profile?->hasExplicitPreferences()) {
            return view('members.index', ['members' => null, 'filters' => [], 'pref' => $me->profile]);
        }
        $members = $this->listable($me)
            ->whereKeyNot($me->id) // 自己不列（首頁推薦也不列自己）
            ->with('profile')
            ->whereHas('profile', fn ($p) => $p->matchesPreferences($me->profile))
            ->when($filters['name'] ?? null, fn ($q, $n) => $q->where('name', 'like', '%' . addcslashes($n, '\%_') . '%'))
            // 最近登入的排前面（舊站 member/search.php 也是）；沒登入過的排最後
            ->orderByRaw('last_login_at IS NULL')->orderByDesc('last_login_at')->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        return view('members.index', ['members' => $members, 'filters' => $filters, 'pref' => $me->profile]);
    }

    // 「認識朋友」列得出來的會員：有個人檔案、email 和手機驗證過、沒暫停或註銷、跟我沒有封鎖關係、沒有結婚
    private function listable(User $me)
    {
        return User::query()
            // 已婚（管理員設的，例如見證通過的夫妻）不列：交友是給單身的（熊叔叔 11/2 TG 選「甲 不出現」）；檔案、日記照常看得到
            ->whereHas('profile', fn ($p) => $p->unmarried())
            ->whereNotNull('email_verified_at') // 還沒驗證 email、手機的新註冊會員不列出來（10/29「1A」）
            ->phoneVerified() // 手機認證過期的也不列（12 個月）
            ->opened() // 還沒開通（個人資料、自我介紹沒填齊）的不列（熊叔叔 12/21 甲）
            ->active() // 帳號設定「啟用帳號」關掉的、註銷的不列
            ->whereNotIn('id', $me->blockRelatedIds()); // 封鎖（任一方）就不列出來
    }

    public function show(Request $request, User $user): View|\Illuminate\Http\Response
    {
        $viewer = $request->user();
        // 對方封鎖我：當作不存在。我封鎖對方：只顯示「已封鎖」和解除按鈕
        abort_if($user->hasBlocked($viewer), 404);
        // 停用（帳號有問題）中的會員：別人看到一句說明（熊叔叔 12/1「前台呈現是帳號有問題停用」），不顯示任何個人資料、也不顯示原因。
        // 只有本來就看得到他的人才會看到這句：註銷的、沒驗證過 email／手機的，照舊當作不存在
        if ($user->isOnHold() && ! $viewer->is($user) && ! $viewer->is_admin && $user->deleted_at === null && $user->hasVerifiedEmail()) {
            return response()->view('members.on-hold', [], 404);
        }
        // 暫停的帳號：當作不存在。久未登入關閉的也一樣（舊站 show_profile.php：complete1<1 一般會員打不開、管理員看得到）
        abort_if(! $user->isVisibleToOthers() && ! $viewer->is($user) && ! $viewer->is_admin, 404);
        // 還沒驗證 email、手機（或手機認證過期）的帳號：會員列表不列，直接打網址也當作不存在（小布 0.22.0 驗收發現）
        abort_if((! $user->hasVerifiedEmail() || ! $user->hasValidPhone() || ! $user->isOpened()) && ! $viewer->is($user) && ! $viewer->is_admin, 404); // 還沒開通的也一樣（12/21）
        if ($viewer->hasBlocked($user)) {
            return view('members.show', ['member' => $user, 'diaries' => collect(), 'isMe' => false, 'iBlocked' => true]);
        }
        // 四個分頁：個人資料（預設）／自我介紹／心情日記／個人相簿
        $tab = in_array($request->query('tab'), ['intro', 'diary', 'album'], true) ? $request->query('tab') : 'info';
        $album = $tab === 'album'
            ? AlbumPhoto::where('user_id', $user->id)->where('status', '!=', 'rejected')->orderBy('id')->get()->filter->visibleTo($viewer)->values()
            : collect();
        $diaries = $tab === 'diary'
            ? $user->diaries()->visibleTo($viewer)
                // 跟心情日記牆同一套卡片：阿們數、我按過沒、留言（不含封鎖對象與停用帳號的）
                ->with(['user.profile'])
                ->withInteractions($viewer)
                ->with(['comments' => fn ($q) => $q->shownTo($viewer)->whereNotIn('user_id', $viewer->blockRelatedIds())->whereHas('user', fn ($u) => $u->active())->with('user.profile')->orderBy('created_at')->orderBy('id')])
                ->orderByDesc('published_on')->orderByDesc('id')->paginate(10)->withQueryString()
            : collect();

        return view('members.show', [
            'member' => $user->load('profile'),
            'tab' => $tab,
            'album' => $album,
            'diaries' => $diaries,
            'isMe' => $viewer->is($user),
            'iBlocked' => false,
            'dialogs' => $this->dialogs($viewer, $user),
        ]);
    }

    // 個人首頁上跳出的送禮物／約會／傳情書對話框要用的資料（熊叔叔 11/6 決定 #7）；不能送的人（自己、沒檔案、封鎖…）回 null，就不放對話框
    private function dialogs(User $me, User $user): ?array
    {
        if ($me->is($user) || ! NoteController::canNote($me, $user) || ! $me->profile()->exists()) {
            return null;
        }

        return [
            'points' => (int) $me->fresh()->points,
            'giftCost' => Points::COSTS['gift'][0],
            'dateCost' => Points::COSTS[MeetupController::COST_TYPE][0],
            'level' => $me->friendLevelWith($user),
            'sentToday' => Gift::where('sender_id', $me->id)->where('recipient_id', $user->id)->whereDate('sent_on', now()->toDateString())->exists(),
            'canNote' => NoteController::canSendNote($me, $user),
            'firstNote' => NoteController::isFirstNote($me, $user), // 新紙條標題必填、回覆可不填（12/2）
        ];
    }

    public function me(Request $request): RedirectResponse
    {
        return redirect()->route('members.show', $request->user());
    }
}
