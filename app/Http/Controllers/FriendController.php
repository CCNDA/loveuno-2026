<?php

namespace App\Http\Controllers;

use App\Models\Friendship;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

// 我的朋友（舊站 my_friends.php／manage_friend_list.php）與解除關係（設計稿 PagePersonal「解除關係」）
class FriendController extends Controller
{
    public function index(Request $request): View
    {
        $me = $request->user();
        $rows = Friendship::where(fn ($q) => $q->where('user_id', $me->id)->orWhere('friend_id', $me->id))
            ->orderByDesc('level')->orderByDesc('leveled_at')->get();
        $blocked = $me->blockRelatedIds();
        $users = User::with('profile')->whereIn('id', $rows->map->otherThan($me))->whereNotIn('id', $blocked)
            // 一般會員看會員頁（MemberController@show）的可見條件：停用、舊站關檔、信箱沒驗證、手機認證過期、還沒開通的不列，
            // 管理員雖然打得開那些會員頁，自己的好友名單也一樣不列。
            // 不然名單上點進去是 404（會員 #1017806 反映；熊叔叔 12/24 選甲「只是不顯示」，關係不刪；Asana 1221820495170009）
            ->active()->whereNotNull('email_verified_at')->phoneVerified()->opened()
            ->get()->keyBy('id');

        // 真實好友、聊天好友、普通好友，各一組
        $groups = [];
        foreach ([3, 2, 1] as $level) {
            $groups[$level] = $rows->where('level', $level)
                ->map(fn (Friendship $f) => ['friend' => $users->get($f->otherThan($me)), 'since' => $f->created_at])
                ->filter(fn ($row) => $row['friend'] !== null)
                ->values();
        }

        return view('friends.index', ['groups' => $groups]);
    }

    public function confirmDestroy(Request $request, User $user): View
    {
        abort_unless(Friendship::between($request->user(), $user), 404);

        return view('friends.delete', ['member' => $user, 'level' => $request->user()->friendLevelWith($user)]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless(Friendship::between($request->user(), $user), 404);
        Friendship::remove($request->user(), $user);

        return redirect()->route('friends.index')->with('status', sprintf('已經和 %s 解除關係了。對方不會收到通知。', $user->name));
    }
}
