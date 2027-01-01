<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\AdminMemberNote;
use App\Models\Diary;
use App\Models\User;
use App\Support\AccountDeleter;
use App\Support\NotEnoughPoints;
use App\Support\Points;
use App\Support\ProfileOptions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 後台：會員搜尋與管理（上線前檢測表 D-02；舊站 admin/member_search、list_member）。
// 熊叔叔 11/2 TG：有問題的帳號「只做停權」（不能登入、別人看不到、資料留著、可以解除）；垃圾帳號也用停權、原因寫「垃圾帳號」。
// 每個動作都寫進 admin_actions。
class MemberAdminController extends Controller
{
    // 停權原因的快速選項（也可以自己寫）
    public const SUSPEND_REASONS = ['垃圾帳號', '騷擾其他會員', '假冒身分', '廣告或詐騙'];

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        // 2026-11-17 Asana 1220377223503375：後台畫面顯示會員編號是「#71」，照抄來搜要找得到
        if (preg_match('/^[#＃]\s*(\d+)$/u', $q, $m)) {
            $q = $m[1];
        }
        $filter = (string) $request->query('filter', '');
        $users = User::query()->with('profile');

        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            // 手機：打「0912-345-678」「0912 345 678」也要找得到（資料庫存的是純數字）
            $digits = preg_replace('/\D/', '', $q);
            $users->where(function ($w) use ($q, $like, $digits) {
                if (ctype_digit($q)) {
                    // 純數字：會員編號（新站、舊站）
                    $w->where('id', (int) $q)->orWhere('legacy_id', (int) $q);
                }
                if (strlen($digits) >= 4) {
                    $w->orWhere('phone', 'like', '%' . $digits . '%');
                }
                $w->orWhere('email', 'like', $like)->orWhere('name', 'like', $like);
            });
        }
        if ($filter === 'suspended') {
            $users->whereNotNull('suspended_at');
        } elseif ($filter === 'deleted') {
            $users->whereNotNull('deleted_at');
        } elseif ($filter === 'unverified') {
            $users->whereNull('deleted_at')->where(fn ($w) => $w->whereNull('email_verified_at')->orWhereNull('phone_verified_at'));
        }

        return view('admin.members.index', [
            'users' => $users->orderByDesc('id')->paginate(30)->withQueryString(),
            'q' => $q,
            'filter' => $filter,
            'suspendedCount' => User::whereNotNull('suspended_at')->count(),
        ]);
    }

    public function show(User $user): View
    {
        $user->load(['profile', 'verifications']);

        return view('admin.members.show', [
            'member' => $user,
            'counts' => [
                '日記' => Diary::where('user_id', $user->id)->count(),
                '傳出的紙條' => DB::table('notes')->where('sender_id', $user->id)->count(),
                '收到的紙條' => DB::table('notes')->where('recipient_id', $user->id)->count(),
                '送出的禮物' => DB::table('gifts')->where('sender_id', $user->id)->count(),
                '好友' => DB::table('friendships')->where('user_id', $user->id)->count(),
                '被檢舉' => DB::table('reports')->where('reported_id', $user->id)->count(),
            ],
            'points' => DB::table('point_transactions')->where('user_id', $user->id)->orderByDesc('id')->limit(10)->get(),
            'actions' => AdminAction::with('admin')->where('user_id', $user->id)->orderByDesc('id')->get(),
            'notes' => AdminMemberNote::with('admin')->where('user_id', $user->id)->orderByDesc('id')->get(), // 內部備註（新的在上面）
            // 註銷紀錄：什麼時候、誰做的（本人或管理員）
            'deletion' => DB::table('account_deletions as d')->leftJoin('users as a', 'a.id', '=', 'd.deleted_by')
                ->where('d.user_id', $user->id)->orderByDesc('d.id')->first(['d.created_at', 'd.deleted_by', 'a.name as by_name']),
            'suspendReasons' => self::SUSPEND_REASONS,
            // 會員在認證頁填的號碼已經是別的帳號認證過的：手動通過時不會設成他的號碼，先讓管理員看到（小布 2026-12-02 審查）
            'phoneOwner' => $user->phoneToCheck() !== null
                ? User::where('phone', $user->phoneToCheck())->whereKeyNot($user->id)->first(['id', 'name']) : null,
            'maritalOptions' => array_merge(ProfileOptions::MARITAL, ProfileOptions::MARITAL_ADMIN),
        ]);
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('suspend', [
            'reason' => ['required', 'string', 'max:200'],
            // 種類：hold＝停用（帳號有問題）、ban＝停權（違規）。沒帶的（舊的呼叫方式）當 ban，跟原本一樣
            'kind' => ['nullable', 'in:hold,ban'],
        ], [], ['reason' => '原因', 'kind' => '種類']);
        $kind = $data['kind'] ?? 'ban';
        abort_if($user->is_admin, 422, '管理員的帳號不能停權。');
        abort_if($user->deleted_at !== null, 422, '已註銷的帳號不用停權。');

        $reason = trim($data['reason']);
        // 檢查和寫入在同一個交易、先鎖住這一列：連按兩次不會留兩筆紀錄、也不會把「停權前的狀態」記成 false
        $done = DB::transaction(function () use ($request, $user, $reason, $kind) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            if ($fresh->suspended_at !== null) {
                return false;
            }
            $prev = (bool) $fresh->is_active;
            $user->forceFill([
                'suspended_at' => now(), 'suspended_reason' => $reason, 'suspend_kind' => $kind,
                'suspend_prev_active' => $prev, 'is_active' => false,
            ])->save();
            AdminAction::record($request->user(), $user, 'suspend', ['reason' => $reason, 'kind' => $kind, 'prev_active' => $prev]);

            return true;
        });
        if (! $done) {
            return $this->back($user, '這個帳號已經是停用或停權中了。');
        }

        return $this->back($user, $kind === 'hold'
            ? sprintf('%s（#%d）已經停用：不能登入，登入時會看到「帳號有問題，請與我們聯繫」；別人看他的頁面會看到「此會員帳號有問題，已停用」。', $user->name, $user->id)
            : sprintf('%s（#%d）已經停權：不能登入，別人也看不到。', $user->name, $user->id));
    }

    // 手動通過手機認證（舊站後台「手動通過」；熊叔叔 2026-12-02）。用在收不到簡訊的會員：
    // 管理員核對過身分（會員用要認證的那支手機傳簡訊來、號碼對得上）之後按。
    public function phoneVerify(Request $request, User $user): RedirectResponse
    {
        abort_if($user->deleted_at !== null, 422, '已註銷的帳號不用認證。');
        $data = $request->validateWithBag('phone', [
            'note' => ['required', 'string', 'max:200'],
            'checked_phone' => ['required', 'string', 'max:30'],
        ], ['checked_phone.required' => '這位會員還沒有填手機號碼，不能手動通過。請他先到認證頁填號碼。'], ['note' => '核對方式']);

        try {
            $done = DB::transaction(function () use ($request, $user, $data) {
                $fresh = User::whereKey($user->id)->lockForUpdate()->first();
                if ($fresh->phone_verified_at !== null && ! \App\Support\Phone::expireIfDue($fresh)) {
                    return 'valid'; // 已經認證過、還沒到期
                }
                // 通過的要跟畫面上核對的是同一支
                $phone = $fresh->phoneToCheck();
                if ($phone === null || $phone !== $data['checked_phone']) {
                    return 'changed';
                }
                // 已經是別的帳號認證過的號碼：不通過，申請留著
                if (User::where('phone', $phone)->whereKeyNot($fresh->id)->exists()) {
                    return 'taken';
                }
                $fresh->forceFill(['phone' => $phone, 'phone_pending' => null, 'phone_code_hash' => null, 'phone_code_expires_at' => null,
                    'phone_code_attempts' => 0, 'phone_verified_at' => now(), 'phone_manual_at' => now()])->save();
                AdminAction::record($request->user(), $user, 'phone_verify', ['note' => trim($data['note']), 'phone' => $phone, 'phone_set' => true]);

                return 'ok';
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'users_phone_unique')) {
                throw $e; // 不是手機號碼重複：照一般錯誤處理，不說成號碼被占用
            }
            $done = 'taken'; // 查完到寫入之間，別的帳號剛好認證了同一支：整筆退回，申請留著
        }

        $error = match ($done) {
            'changed' => '沒有通過：您打開這一頁以後，會員換了手機號碼。請看現在的號碼，重新核對一次。',
            'taken' => '沒有通過：這個號碼已經是別的帳號認證過的，一支手機只能認證一個帳號。他的申請還留著。',
            default => null,
        };
        if ($error !== null) {
            return redirect()->route('admin.members.show', $user)->withErrors(['checked_phone' => $error], 'phone')->withInput($request->only('note'));
        }

        return $this->back($user, $done === 'valid'
            ? '這位會員的手機認證還有效，不用再通過。'
            : sprintf('%s（#%d）的手機認證已經手動通過。', $user->name, $user->id));
    }

    public function unsuspend(Request $request, User $user): RedirectResponse
    {
        // 舊站帶過來的停權／停用（legacy_status < 0）也在這裡解除：2027-01-01 開站後舊站後台只能看、同步永久停掉，
        // 沒有別的地方可以解除（原本公測期間擋在這裡、要到舊站解除；熊叔叔 2026-12-02 選乙，只適用並行期間）
        $done = DB::transaction(function () use ($request, $user) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            if ($fresh->suspended_at === null) {
                return false;
            }
            $active = $fresh->suspend_prev_active ?? true; // 停權前會員自己有沒有關「啟用帳號」
            // 舊站狀態原值記在紀錄裡；解除後改成 2（舊站「正常」），不然他解除了還會被當成舊站停權中（現況統計也不會算他）
            $legacy = $fresh->legacyBlocked() ? (int) $fresh->legacy_status : null;
            AdminAction::record($request->user(), $user, 'unsuspend', ['was_reason' => $fresh->suspended_reason, 'restore_active' => $active]
                + ($legacy !== null ? ['was_legacy_status' => $legacy] : []));
            $user->forceFill(($legacy !== null ? ['legacy_status' => 2] : []) + [
                'suspended_at' => null, 'suspended_reason' => '', 'suspend_kind' => null, 'suspend_prev_active' => null, 'is_active' => $active,
            ])->save();

            return true;
        });
        if (! $done) {
            return $this->back($user, '這個帳號沒有停權。');
        }

        $msg = sprintf('%s（#%d）已經解除停權，可以登入了。', $user->name, $user->id);
        if (! $user->is_active) {
            $msg .= '（停權前會員自己關掉了「啟用帳號」，所以別人還是看不到，要等他自己打開。）';
        }

        return $this->back($user, $msg);
    }

    public function marital(Request $request, User $user): RedirectResponse
    {
        $this->guardSuper($request, $user);
        abort_if($user->profile === null, 422, '這位會員還沒有個人檔案。');
        $data = $request->validateWithBag('marital', [
            'marital' => ['required', Rule::in(array_merge(ProfileOptions::MARITAL, ProfileOptions::MARITAL_ADMIN))],
            'note' => ['nullable', 'string', 'max:200'],
        ], [], ['marital' => '婚姻狀況', 'note' => '說明']);

        $before = (string) $user->profile->marital;
        if ($before === $data['marital']) {
            return $this->back($user, '婚姻狀況沒有變。');
        }
        DB::transaction(function () use ($request, $user, $before, $data) {
            $user->profile->forceFill(['marital' => $data['marital']])->save();
            AdminAction::record($request->user(), $user, 'marital', ['from' => $before, 'to' => $data['marital'], 'note' => trim((string) ($data['note'] ?? ''))]);
        });

        return $this->back($user, sprintf('婚姻狀況改成「%s」了。', $data['marital']));
    }

    public function points(Request $request, User $user): RedirectResponse
    {
        $this->guardSuper($request, $user);
        abort_if($user->deleted_at !== null, 422, '已註銷的帳號不能加減點。');
        abort_if($user->is($request->user()), 422, '不能幫自己加減點，請另一位管理員處理。'); // 兩面審查 11/2
        $data = $request->validateWithBag('points', [
            'amount' => ['required', 'integer', 'between:-1000,1000', 'not_in:0'],
            'reason' => ['required', 'string', 'min:2', 'max:50'],
        ], ['amount.not_in' => '點數不能是 0。'], ['amount' => '點數', 'reason' => '原因']);

        $amount = (int) $data['amount'];
        $reason = trim($data['reason']);
        try {
            DB::transaction(function () use ($request, $user, $amount, $reason) {
                Points::adjust($user, $amount, $reason);
                AdminAction::record($request->user(), $user, 'points', ['amount' => $amount, 'reason' => $reason, 'balance' => $user->points]);
            });
        } catch (NotEnoughPoints) {
            return back()->withErrors(['amount' => sprintf('積點不夠扣：現在只有 %d 點。', $user->fresh()->points)], 'points')->withInput();
        }

        return $this->back($user, sprintf('%s %d 點了，現在是 %d 點。', $amount > 0 ? '加' : '扣', abs($amount), $user->points));
    }

    public function rename(Request $request, User $user): RedirectResponse
    {
        $this->guardSuper($request, $user);
        abort_if($user->deleted_at !== null, 422, '已註銷的帳號不能改暱稱。');
        $data = $request->validateWithBag('rename', [
            'name' => ['required', 'string', 'max:20'], // 跟註冊頁一樣
        ], [], ['name' => '暱稱']);

        $name = trim($data['name']);
        $before = $user->name;
        if ($before === $name) {
            return $this->back($user, '暱稱沒有變。');
        }
        DB::transaction(function () use ($request, $user, $before, $name) {
            $user->forceFill(['name' => $name])->save();
            AdminAction::record($request->user(), $user, 'rename', ['from' => $before, 'to' => $name]);
        });

        return $this->back($user, sprintf('暱稱從「%s」改成「%s」了。', $before, $name));
    }

    // 管理員權限（熊叔叔 11/2 TG：只有最高管理員可以設定）。
    // 不能動自己（免得把自己鎖在外面）；最後一位管理員、最後一位最高管理員不能取消；已註銷、停權中的不能設成管理員。
    public function role(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        abort_unless($me->is_super_admin, 403, '只有最高管理員可以設定管理員。');
        $data = $request->validateWithBag('role', ['change' => ['required', Rule::in(array_keys(AdminAction::ROLE_CHANGES))]], [], ['change' => '權限']);
        abort_if($user->is($me), 422, '不能改自己的權限，請另一位最高管理員幫忙。');

        $change = $data['change'];
        if (in_array($change, ['admin_on', 'super_on'], true) && ($user->deleted_at !== null || $user->suspended_at !== null)) {
            return $this->back($user, '已註銷或停權中的帳號不能設成管理員。');
        }

        // 「最後一位」的檢查和寫入放在同一個交易，先鎖住全部管理員：兩位最高管理員同時互相取消，第二個會被擋下
        $msg = DB::transaction(function () use ($me, $user, $change) {
            $admins = User::where('is_admin', true)->lockForUpdate()->get(['id', 'is_admin', 'is_super_admin']);
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            if ($change === 'admin_off' && $fresh->is_admin && $admins->count() <= 1) {
                return '這是最後一位管理員，不能取消。';
            }
            if (in_array($change, ['admin_off', 'super_off'], true) && $fresh->is_super_admin && $admins->where('is_super_admin', true)->count() <= 1) {
                return '這是最後一位最高管理員，不能取消。';
            }
            $before = ['admin' => (bool) $fresh->is_admin, 'super' => (bool) $fresh->is_super_admin];
            $after = match ($change) {
                'admin_on' => ['admin' => true, 'super' => $before['super']],
                'admin_off' => ['admin' => false, 'super' => false], // 不是管理員就不會是最高管理員
                'super_on' => ['admin' => true, 'super' => true],
                'super_off' => ['admin' => $before['admin'], 'super' => false],
            };
            if ($before === $after) {
                return '權限沒有變。';
            }
            $user->forceFill(['is_admin' => $after['admin'], 'is_super_admin' => $after['super']])->save();
            AdminAction::record($me, $user, 'role', ['change' => $change, 'from' => $before, 'to' => $after]);

            return sprintf('%s（#%d）現在%s。', $user->name, $user->id, $user->roleLabel());
        });

        return $this->back($user, $msg);
    }

    // 代為註銷（2026-11-26 小芯（Asana 1220690700083353）；熊叔叔 11/19 TG：舊站刪除帳號要刪資料、保留會員 ID、記刪除時間，新版也要）
    // 跟會員自己註銷同一套清除（AccountDeleter）；不能恢復，所以：只有最高管理員、要填原因、要再輸入一次會員編號；
    // 管理員帳號要先取消權限；不能註銷自己（請用帳號設定，要輸入密碼）。只是暫時不讓他登入請用停權。
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        abort_unless($me->is_super_admin, 403, '只有最高管理員可以代為註銷會員。');
        abort_if($user->is($me), 422, '不能在這裡註銷自己，請到「帳號設定」自己註銷。');
        abort_if($user->is_admin, 422, '管理員的帳號要先取消管理員權限，才能註銷。');
        if ($user->deleted_at !== null) {
            return $this->back($user, '這個帳號已經註銷了。');
        }
        $data = $request->validateWithBag('delete', [
            'reason' => ['required', 'string', 'min:4', 'max:1000'],
            'confirm_id' => ['required', 'in:' . $user->id],
        ], ['confirm_id.in' => '會員編號不對，請照上面寫的編號輸入。'], ['reason' => '註銷原因', 'confirm_id' => '會員編號']);
        $reason = trim($data['reason']);

        $done = AccountDeleter::delete($user, $reason, $me, fn () => AdminAction::record($me, $user, 'delete', ['reason' => $reason]));
        if (! $done) {
            return $this->back($user, '這個帳號已經註銷了。');
        }

        return $this->back($user, '已經代為註銷 #' . $user->id . '：個資、照片、日記已清掉，會員編號和紙條、禮物、檢舉紀錄留著。');
    }

    // 最高管理員的資料只有最高管理員能改（熊叔叔 11/2 TG 選「甲 不行」）
    private function guardSuper(Request $request, User $user): void
    {
        abort_if($user->is_super_admin && ! $request->user()->is_super_admin, 403, '最高管理員的資料只有最高管理員能改。');
    }

    // 內部備註（熊叔叔 12/19 TG；選甲＝一則一則累加、記誰何時寫、舊的不能改）：任何管理員都可以寫，會員看不到
    public function note(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('note', [
            'body' => ['required', 'string', 'max:' . AdminMemberNote::MAX],
        ], ['body.required' => '請寫備註內容。'], ['body' => '備註']);
        // 前後空白、只有空白的情況由全站的 TrimStrings／ConvertEmptyStringsToNull 處理（只有空白 → null → required 擋下）
        AdminMemberNote::create(['user_id' => $user->id, 'admin_id' => $request->user()->id, 'body' => $data['body']]);

        return redirect(route('admin.members.show', $user) . '#notes-title')->with('status', '備註加上去了。');
    }

    private function back(User $user, string $status): RedirectResponse
    {
        return redirect()->route('admin.members.show', $user)->with('status', $status);
    }
}
