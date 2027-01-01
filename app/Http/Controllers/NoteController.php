<?php

namespace App\Http\Controllers;

use App\Models\Friendship;
use App\Models\Note;
use App\Models\User;
use App\Notifications\NewActivity;
use App\Support\WebPush;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

// 傳紙條（熊叔叔 11/6 照設計 402:13701「情書」樣式；12/2 改成討論串：「新議題和回覆是要切開不是像現在綁一起」）。
// 一張新紙條＝一個主題（notes.thread_id 指向主題那一張，主題自己指向自己），回覆掛在主題下面。
// 左邊：主題清單（可勾選刪除，只刪自己這邊）。右邊三種：沒選／和某人的主題＋寫新紙條／一個主題的往來＋回覆。
// 只能寄給已驗證 email 的會員；不能寄給自己；一則最多 1000 字（版型文字「內文長度不可超過1000個字」）。
class NoteController extends Controller
{
    public function index(Request $request): View
    {
        return view('notes.index', ['threads' => $this->threadList($request->user()), 'other' => null, 'root' => null, 'notes' => collect()]);
    }

    // 可以傳紙條的對象：不是自己、email 已驗證、有個人檔案（跟「認識朋友」列得出來的人一致）
    public static function canNote(User $me, User $user): bool
    {
        // 協會帳號（歡迎紙條）：協會帳號本身可能沒手機認證、沒個人檔案，也不在交友名單；只要沒封鎖就能看、能回
        if (\App\Support\Onboarding::isWelcomeSender($user) || \App\Support\Onboarding::isWelcomeSender($me)) {
            // 協會帳號設成暫停（不進交友名單）也要能回會員（小布 12/21 複審）
            return ! $me->is($user) && ($me->is_active || \App\Support\Onboarding::isWelcomeSender($me)) && $user->deleted_at === null && ! $me->blockedEitherWay($user); // 註銷的不寫（小雙 12/21）
        }
        // 管理員（特權帳號）：管理員寫給會員、會員回寫過紙條給他的管理員，比照協會帳號
        // （管理員可能沒手機認證、沒個人檔案；回報的會員也可能還沒填完資料）
        if (self::staffLine($me, $user)) {
            return ! $me->is($user) && ($me->is_active || $me->is_admin) && $user->deleted_at === null && ! $me->blockedEitherWay($user);
        }

        // 雙方都要是啟用中的（暫停的人也不能主動傳，不然對方回不了）
        return ! $me->is($user) && $user->hasVerifiedEmail() && $user->hasValidPhone() && $user->isOpened() && $user->isVisibleToOthers() && $me->is_active
            && $user->profile()->exists() && ! $me->blockedEitherWay($user);
    }

    // 可以寄紙條：上面的條件，再加上已經互送禮物成為「普通好友」（熊叔叔 11/6 TG「傳紙條需要相互完成送禮物才能開啟」，交友三步驟第二步）
    public static function canSendNote(User $me, User $user): bool
    {
        return self::canNote($me, $user) && (\App\Support\Onboarding::isWelcomeSender($user) || \App\Support\Onboarding::isWelcomeSender($me)
            || self::staffLine($me, $user) // 管理員寫給會員、會員回覆管理員：不用先互送禮物（熊叔叔 12/23）
            || $me->friendLevelWith($user) >= 1); // 回覆協會帳號不用先互送禮物
    }

    // 熊叔叔 2026-12-23 TG 三題都選甲：特權帳號＝所有管理員；會員回覆特權帳號的紙條不受「要互送禮物」限制。
    // 會員那一邊只在「這位管理員寫過紙條給我」時才放行，不會變成任何會員都能直接寫給任何管理員。
    public static function staffLine(User $me, User $user): bool
    {
        if ($me->is($user)) {
            return false;
        }

        return (bool) $me->is_admin
            || ($user->is_admin && Note::where('sender_id', $user->id)->where('recipient_id', $me->id)->exists());
    }

    // 寄出一張紙條之後的通知（推播＋Email 通知），寫紙條和後台回覆回報共用
    public static function announce(User $me, User $user, Note $note, bool $isReply): void
    {
        Friendship::raiseByNotes($me, $user); // 互傳紙條夠多：普通好友 → 聊天好友
        defer(fn () => WebPush::notify($user, [ // 有開推播的裝置；不放紙條內容
            'title' => $me->name . ($isReply ? ' 回覆了您的紙條' : ' 傳了一張紙條給您'),
            'body' => '',
            'url' => route('notes.thread', $note->thread_id ?? $note->id) . '#note-' . $note->id,
            'counted' => true,
        ]));
        if ($user->notify_email) { // 帳號設定「Email 通知」；回應送出後才寄，不拖慢送出
            defer(fn () => $user->notify(new NewActivity('一張新紙條', route('notes.index'))));
        }
    }

    // 我封鎖對方、或對方暫停／註銷了：還能唯讀看以前的紙條（被騷擾時要留證據），不能再寄
    // 對方現在還不能收紙條（email 沒驗證、手機沒認證或過期、還沒開通、沒有個人檔案）：也是唯讀。2027-01-01 開站當天抓到：清單列得出來、點進去卻 404
    private static function readOnly(User $me, User $user): bool
    {
        return ! $me->is($user) && ($me->hasBlocked($user)
            // 對方註銷了：以前的紙條一律唯讀（不受協會帳號、管理員例外影響，不然會變 404 打不開；小雙 12/23 審 PR #35）
            || ($user->deleted_at !== null && Note::between($me, $user)->exists())
            || (! \App\Support\Onboarding::isWelcomeSender($user) && ! self::staffLine($me, $user) && ! $user->isVisibleToOthers() && Note::between($me, $user)->exists())
            || self::waitingForOther($me, $user));
    }

    // 對方帳號正常、也沒有誰封鎖誰，只差下面列的幾種，而且以前寫過紙條。對方封鎖我的照舊 404。
    // 原因一種一種寫明，不寫成「只要不能寄就唯讀」；畫面也不說是哪一種（小鹿 2027-01-01 審 PR #79）
    private static function waitingForOther(User $me, User $user): bool
    {
        return $me->is_active && $user->deleted_at === null && $user->isVisibleToOthers() && ! $me->blockedEitherWay($user)
            && (! $user->hasVerifiedEmail() || ! $user->hasValidPhone() || ! $user->isOpened() || ! $user->profile()->exists())
            && ! self::canNote($me, $user) && Note::between($me, $user)->exists(); // 協會帳號、管理員那條線本來就能寄，不改成唯讀
    }

    // 和某一位的紙條：兩人之間的主題清單＋寫新紙條（新主題）
    public function show(Request $request, User $user): View
    {
        $me = $request->user();
        $readOnly = self::readOnly($me, $user);
        abort_unless($readOnly || self::canNote($me, $user), 404);

        return view('notes.index', ['threads' => $this->threadList($me), 'other' => $user, 'root' => null, 'notes' => collect(),
            'topics' => $this->threadList($me, $user), 'readOnly' => $readOnly, 'needGifts' => ! $readOnly && ! self::canSendNote($me, $user)]);
    }

    // 一個主題：主題那一張＋底下的回覆。網址帶的是主題那一張的 id（帶到回覆的 id 也會找回它的主題）
    public function thread(Request $request, Note $note): View
    {
        $me = $request->user();
        $root = $note->thread_id && $note->thread_id !== $note->id ? Note::findOrFail($note->thread_id) : $note;
        abort_unless(in_array($me->id, [$root->sender_id, $root->recipient_id], true), 404);
        $user = User::findOrFail($root->sender_id === $me->id ? $root->recipient_id : $root->sender_id);
        $readOnly = self::readOnly($me, $user);
        abort_unless($readOnly || self::canNote($me, $user), 404);

        $notes = Note::where('thread_id', $root->id)->visibleTo($me)->orderBy('created_at')->orderBy('id')->get();
        abort_if($notes->isEmpty(), 404); // 這個主題我這邊整串刪掉了

        // 打開主題＝這個主題裡對方寄給我的都算讀過（別的主題不動）
        Note::where('thread_id', $root->id)->where('recipient_id', $me->id)->whereNull('read_at')->update(['read_at' => now()]);

        return view('notes.index', ['threads' => $this->threadList($me), 'other' => $user, 'root' => $root, 'notes' => $notes,
            'readOnly' => $readOnly, 'needGifts' => ! $readOnly && ! self::canSendNote($me, $user)]);
    }

    // 寄出。沒帶 thread＝新紙條（新主題，標題必填）；帶 thread＝回覆那個主題（不用標題）
    public function store(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        abort_unless(self::canNote($me, $user), 404);

        $root = null;
        if ($request->filled('thread')) {
            // 只能回覆「我和這一位之間」的主題：別人的主題 id 帶進來一律 404
            $root = Note::query()->between($me, $user)->whereColumn('thread_id', 'id')->find((int) $request->input('thread'));
            abort_unless($root, 404);
        }
        $back = $root ? route('notes.thread', $root) : route('notes.show', $user);
        if (! self::canSendNote($me, $user)) {
            return redirect($back)->with('status', '要先互送禮物成為「普通好友」，才能傳紙條。');
        }

        // 熊叔叔 12/1「紙條回覆就不一定要打標題，新紙條才要」；12/2 新主題和回覆切開 → 回覆不再有標題欄
        $data = $request->validate(
            ['title' => [$root ? 'nullable' : 'required', 'string', 'max:20'], 'body' => ['required', 'string', new \App\Rules\LuMax(1000)]],
            ['body.required' => '請輸入內容。', 'title.max' => '標題最多 20 個字。',
                'title.required' => '新紙條請寫個標題。'],
            ['body' => '內容', 'title' => '標題'],
        );

        $note = new Note(['body' => trim(\App\Support\LuEmoji::normalize($data['body'])), 'title' => $root ? self::replyTitle($root) : trim($data['title'])]);
        $note->sender_id = $me->id;
        $note->recipient_id = $user->id;
        $note->thread_id = $root?->id; // 新主題：存好以後由 Note 自己把 thread_id 補成自己的 id
        $note->save();
        self::announce($me, $user, $note, $root !== null);

        return redirect(route('notes.thread', $note->thread_id) . '#note-' . $note->id)->with('status', $root ? '回覆送出了。' : '紙條送出了。')
            ->with('sent_note', $note->id); // 紙條串裡剛送出的這張落下貼上（熊叔叔 12/1）
    }

    // 兩人之間還沒有任何紙條（不管誰寄的、也不管有沒有被其中一邊刪掉）
    public static function isFirstNote(User $me, User $other): bool
    {
        return ! Note::query()->between($me, $other)->exists();
    }

    // 回覆存的標題：「Re: 主題的標題」（最多 20 字）。主題自己沒有標題（舊站搬來的）就留空：
    // 不然會把對方內文的前幾個字永久存成我這張的標題（小布 2026-12-02 審查）。
    private static function replyTitle(Note $root): ?string
    {
        $base = trim((string) preg_replace('/^(?:\s*Re[:：]\s*)+/iu', '', trim((string) $root->title)));

        return $base === '' ? null : mb_substr('Re: ' . $base, 0, 20);
    }

    // 勾選刪除（熊叔叔 11/6 照設計）：只把「我這邊」標成刪掉，對方那邊還在。
    // threads[]＝整個主題（主題＋回覆）；ids[]＝單張（舊的做法，留著相容）。只動得到自己寄的或寄給自己的。
    public function destroy(Request $request): RedirectResponse
    {
        $me = $request->user();
        $clean = fn (string $key) => collect((array) $request->input($key, []))->map(fn ($v) => (int) $v)->filter()->unique()->take(200)->all();
        [$threads, $ids] = [$clean('threads'), $clean('ids')];
        if (! $threads && ! $ids) {
            return redirect()->route('notes.index')->with('status', '請先勾選要刪除的紙條。');
        }
        $pick = fn ($q) => $q->where(fn ($w) => $w->whereIn('thread_id', $threads ?: [0])->orWhereIn('id', $ids ?: [0]));
        $n = $pick(Note::query())->where('sender_id', $me->id)->whereNull('sender_deleted_at')->update(['sender_deleted_at' => now()])
            + $pick(Note::query())->where('recipient_id', $me->id)->whereNull('recipient_deleted_at')->update(['recipient_deleted_at' => now()]);

        return redirect()->route('notes.index')->with('status', "刪掉了 {$n} 張紙條。");
    }

    // 主題清單：我看得到的每個主題一列，最近有動靜的在前；封鎖我的人不列。$with 有給＝只列和這一位的。
    // 每列：root 主題那一張、last 最新一張、other 對方、count 張數、unread 寄給我還沒讀的張數、mine 主題是不是我開的
    private function threadList(User $me, ?User $with = null): Collection
    {
        $blockedBy = $me->blockedByIds() ?: [0];
        $rows = Note::query()->visibleTo($me)->whereNotNull('thread_id')
            ->when($with, fn ($q) => $q->between($me, $with))
            ->whereNotIn('sender_id', $blockedBy)->whereNotIn('recipient_id', $blockedBy)
            ->selectRaw('thread_id, MAX(id) AS last_id, COUNT(*) AS n')
            ->selectRaw('SUM(CASE WHEN recipient_id = ? AND read_at IS NULL THEN 1 ELSE 0 END) AS unread', [$me->id])
            ->groupBy('thread_id')->orderByDesc('last_id')->limit(100)->toBase()->get();

        $notes = Note::whereIn('id', $rows->pluck('thread_id')->merge($rows->pluck('last_id'))->unique())->get()->keyBy('id');
        $otherId = fn (Note $n) => $n->sender_id === $me->id ? $n->recipient_id : $n->sender_id;
        $users = User::with('profile')->whereIn('id', $notes->map($otherId)->unique())->get()->keyBy('id');

        return $rows->map(function ($r) use ($me, $notes, $users, $otherId) {
            $root = $notes[$r->thread_id] ?? null;
            $last = $notes[$r->last_id] ?? null;
            $other = $root ? ($users[$otherId($root)] ?? null) : null;

            return (object) ['root' => $root, 'last' => $last, 'other' => $other, 'count' => (int) $r->n, 'unread' => (int) $r->unread,
                'mine' => $root && $root->sender_id === $me->id, 'blocked' => $other && $me->hasBlocked($other)];
        })->filter(fn ($t) => $t->root && $t->last && $t->other)->values();
    }
}
