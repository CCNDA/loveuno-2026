<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Support\LuEmoji;
use App\Support\PhotoStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// D-03（Asana 1221669085997774，熊叔叔 12/12 TG「甲 上線前做好」）：後台隱藏／恢復／刪除日記、代禱、留言。
// 隱藏：別人看不到、作者自己看得到（畫面有標示）；恢復：回到原樣；刪除：要勾確認，跟作者自己刪一樣（附圖、阿們、留言跟著刪）。
// 每個動作都要寫原因，記進 admin_actions（對象是內容的作者，會員管理頁看得到）。
class ContentAdminController extends Controller
{
    public const REASONS = ['廣告或詐騙', '騷擾或人身攻擊', '不雅內容', '個資外露'];

    private const LIMIT = 50;

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $member = (int) $request->query('member', 0);
        $type = (string) $request->query('type', 'all');
        if (! in_array($type, ['all', 'diary', 'prayer', 'comment'], true)) {
            $type = 'all';
        }
        $onlyHidden = $request->boolean('hidden');
        $like = '%' . addcslashes($q, '%_\\') . '%';

        $diaries = collect();
        if ($type !== 'comment') {
            $diaries = Diary::with('user:id,name')
                ->when($type === 'diary', fn (Builder $b) => $b->where('is_prayer', false))
                ->when($type === 'prayer', fn (Builder $b) => $b->where('is_prayer', true))
                ->when($member > 0, fn (Builder $b) => $b->where('user_id', $member))
                ->when($q !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like)))
                ->when($onlyHidden, fn (Builder $b) => $b->whereNotNull('hidden_at'))
                ->orderByDesc('id')->limit(self::LIMIT)->get();
        }
        $comments = collect();
        if ($type === 'all' || $type === 'comment') {
            $comments = DiaryComment::with(['user:id,name', 'diary:id,title,is_prayer'])
                ->when($member > 0, fn (Builder $b) => $b->where('user_id', $member))
                ->when($q !== '', fn (Builder $b) => $b->where('body', 'like', $like))
                ->when($onlyHidden, fn (Builder $b) => $b->whereNotNull('hidden_at'))
                ->orderByDesc('id')->limit(self::LIMIT)->get();
        }

        return view('admin.content', [
            'diaries' => $diaries, 'comments' => $comments, 'limit' => self::LIMIT,
            'q' => $q, 'member' => $member ?: '', 'type' => $type, 'onlyHidden' => $onlyHidden,
            'reasons' => self::REASONS,
        ]);
    }

    public function diary(Request $request, Diary $diary, string $op): RedirectResponse
    {
        $kind = $diary->is_prayer ? 'prayer' : 'diary';
        $label = ($diary->is_prayer ? '代禱事項' : '日記') . '〈' . LuEmoji::plain($diary->title) . '〉'; // 處理訊息是純文字：表情代碼換〔中文名〕

        return $this->apply($request, $op, $kind, $diary->id, $label, $diary, function (Diary $fresh) {
            $path = $fresh->image_path;
            $owner = (int) $fresh->user_id;
            $fresh->delete(); // 阿們、留言跟著刪（cascade）
            if ($path) {
                // 附圖等交易真的寫進去才刪，交易退回時圖還在（小雙 12/23 審查建議）
                DB::afterCommit(fn () => PhotoStore::delete($path, 'admin_diary_delete', $owner));
            }
        });
    }

    public function comment(Request $request, DiaryComment $comment, string $op): RedirectResponse
    {
        $label = '留言（在〈' . LuEmoji::plain($comment->diary?->title ?? '') . '〉）';

        return $this->apply($request, $op, 'comment', $comment->id, $label, $comment, fn (DiaryComment $fresh) => $fresh->delete());
    }

    private function apply(Request $request, string $op, string $kind, int $id, string $label, Diary|DiaryComment $item, callable $delete): RedirectResponse
    {
        $anchor = ($kind === 'comment' ? 'c' : 'd') . $id;
        $rules = ['reason' => ['required', 'string', 'max:200']];
        if ($op === 'delete') {
            $rules['confirm'] = ['accepted'];
        }
        $v = validator($request->all(), $rules, [
            'reason.required' => '請寫原因（會記進管理紀錄）。',
            'confirm.accepted' => '刪除救不回來，請先勾「確定要刪除」。',
        ], ['reason' => '原因']);
        if ($v->fails()) {
            return redirect()->to(self::backUrl($request) . '#' . $anchor)->withErrors($v, $anchor)->withInput();
        }
        $reason = trim($v->validated()['reason']);
        $admin = $request->user();
        $author = $item->user;
        abort_unless($author !== null, 404);
        $excerpt = mb_substr($kind === 'comment' ? $item->body : LuEmoji::plain($item->title), 0, 60); // 標題的表情代碼換〔中文名〕，不會切在代碼中間
        $detail = ['kind' => $kind, 'id' => $id, 'excerpt' => $excerpt, 'reason' => $reason];

        $msg = DB::transaction(function () use ($op, $item, $admin, $author, $detail, $delete, $label) {
            $fresh = $item->newQuery()->lockForUpdate()->find($item->getKey());
            abort_unless($fresh !== null, 404);
            switch ($op) {
                case 'hide':
                    if ($fresh->hidden_at !== null) {
                        return $label . '本來就是隱藏的。';
                    }
                    $fresh->forceFill(['hidden_at' => now(), 'hidden_by' => $admin->id])->save();
                    AdminAction::record($admin, $author, 'content_hide', $detail);

                    return $label . '隱藏了：別人看不到，作者自己看得到。';
                case 'unhide':
                    if ($fresh->hidden_at === null) {
                        return $label . '本來就沒有隱藏。';
                    }
                    $fresh->forceFill(['hidden_at' => null, 'hidden_by' => null])->save();
                    AdminAction::record($admin, $author, 'content_unhide', $detail);

                    return $label . '恢復了。';
                default: // delete
                    AdminAction::record($admin, $author, 'content_delete', $detail);
                    $delete($fresh);

                    return $label . '刪掉了。';
            }
        });

        // 刪除：回列表頂端，訊息放頁首。隱藏／恢復：跳回這一筆，訊息放在這一筆裡（放頁首會被捲走、看不到；12/19 截圖發現）
        if ($op === 'delete') {
            return redirect()->to(self::backUrl($request))->with('status', $msg);
        }

        return redirect()->to(self::backUrl($request) . '#' . $anchor)->with('content_done', [$anchor, $msg]);
    }

    // 做完回到原本的搜尋條件（表單帶 back＝原本的查詢字串）；只收這頁自己的欄位，不用 Referer（避免被導去別的網站）
    private static function backUrl(Request $request): string
    {
        parse_str((string) $request->input('back', ''), $in);
        $keep = array_filter(array_intersect_key($in, array_flip(['q', 'member', 'type', 'hidden'])), fn ($v) => is_string($v) && $v !== '');

        return route('admin.content', $keep);
    }
}
