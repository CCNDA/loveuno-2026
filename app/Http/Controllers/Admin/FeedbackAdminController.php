<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\NoteController;
use App\Models\Feedback;
use App\Models\Note;
use App\Notifications\FeedbackReplied;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

// 管理員看「回報問題／建議」，彙整成待辦（熊叔叔 11/2 fb-A）：可以篩狀態、類型、會員，看同一個人送了幾則，匯出 CSV
class FeedbackAdminController extends Controller
{
    public function index(Request $request): View
    {
        $f = $this->filters($request);

        return view('admin.feedback', [
            'items' => $this->query($f)->with(['user', 'handler', 'replier'])
                ->orderByRaw("FIELD(status, 'open', 'doing', 'done')")->orderByDesc('created_at')
                ->paginate(30)->withQueryString(),
            'filters' => $f,
            // 同一個人送了幾則（列表上每一則旁邊顯示）
            'perUser' => Feedback::whereNotNull('user_id')->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id'),
        ]);
    }

    // 匯出目前篩出來的（Excel 開得起來：UTF-8 加 BOM）
    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($this->filters($request))->with('user')->orderBy('id')->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['編號', '時間', '狀態', '類型', '會員編號', '暱稱', 'Email', '頁面', '裝置', '環境', '內容', '有截圖']);
            foreach ($rows as $r) {
                fputcsv($out, array_map(fn ($v) => self::csvSafe((string) $v), [$r->id, $r->created_at->shown()->format('Y-m-d H:i'), Feedback::STATUSES[$r->status] ?? $r->status, $r->kindLabel(),
                    $r->user_id, $r->user?->name, $r->email, $r->page, $r->deviceLabel(), $r->context, $r->body, $r->screenshot_path ? '有' : '']));
            }
            fclose($out);
        }, 'feedback-' . now()->shown()->format('Ymd-Hi') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function status(Request $request, Feedback $feedback): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Feedback::STATUSES))]]);
        $feedback->forceFill([
            'status' => $data['status'],
            'handled_by' => $data['status'] === 'open' ? null : $request->user()->id,
            'handled_at' => $data['status'] === 'open' ? null : now(),
        ])->save();

        return back()->with('status', sprintf('第 %d 則改成「%s」了。', $feedback->id, Feedback::STATUSES[$data['status']]));
    }

    // 回覆回報（熊叔叔 12/16 TG；12/23 三題都選甲）：有會員 → 用管理員自己的帳號寄紙條（會員可以直接回，不用先互送禮物）；
    // 沒登入但留了 Email → 寄信。回覆的內容、方式、誰、什麼時候都記在這一則上；還沒處理的改成處理中。
    public function reply(Request $request, Feedback $feedback): RedirectResponse
    {
        $data = $request->validate(
            ['reply' => ['required', 'string', 'max:1000']],
            ['reply.required' => '請輸入回覆的內容。', 'reply.max' => '回覆最多 1000 個字。'],
        );
        $admin = $request->user();
        $body = trim($data['reply']);
        if ($body === '') {
            return back()->withErrors(['reply' => '請輸入回覆的內容。'])->withInput();
        }

        $via = $feedback->replyChannel();
        $member = null;
        if ($via === 'note') {
            $member = $feedback->user;
            if ($member->is($admin)) {
                return back()->with('status', sprintf('第 %d 則是您自己送的回報，不用回覆。', $feedback->id));
            }
            if (! NoteController::canSendNote($admin, $member)) { // 封鎖了、註銷了
                return back()->with('status', sprintf('第 %d 則的會員現在收不到紙條（封鎖或已註銷），沒有寄出。', $feedback->id));
            }
        } elseif ($via !== 'email') {
            return back()->with('status', sprintf('第 %d 則沒有登入也沒有留 Email，沒辦法回覆。', $feedback->id));
        }

        // 防重複回覆（小布 12/23 審查 PR #38 順手補）：表單帶著「開頁時看到的上一次回覆時間」(seen)，
        // 只有資料庫裡還是那個時間才寫得進去——連按兩下、或別的管理員在您開頁之後已經回了，第二次就不送。
        // 刻意要「再回覆一次」的（重新整理過、看到上一次回覆）照樣可以。
        $seen = $request->input('seen');
        $seen = is_string($seen) && $seen !== '' ? $seen : null;
        $before = ['replied_at' => $feedback->getRawOriginal('replied_at'), 'replied_by' => $feedback->replied_by];
        $claimAt = now()->startOfSecond();
        $claim = Feedback::whereKey($feedback->id);
        $seen === null ? $claim->whereNull('replied_at') : $claim->where('replied_at', $seen);
        if ($claim->update(['replied_at' => $claimAt, 'replied_by' => $admin->id]) === 0) {
            $feedback->refresh()->load('replier');

            return back()->with('status', sprintf(
                '第 %d 則在您打開這頁之後，%s 已經在 %s 回覆了，這次沒有送出；請看過再決定要不要再回覆一次。',
                $feedback->id,
                $feedback->replier?->name ?? '（已移除的管理員）',
                $feedback->replied_at?->shown()->format('Y/n/j H:i') ?? '剛剛',
            ))->withInput();
        }

        if ($via === 'note') {
            $note = new Note(['title' => '回覆您的回報（第 ' . $feedback->id . ' 則）', 'body' => $body]);
            $note->sender_id = $admin->id;
            $note->recipient_id = $member->id;
            $note->save();
            NoteController::announce($admin, $member, $note, false);
        } else {
            try {
                Notification::route('mail', $feedback->email)->notify(new FeedbackReplied($feedback, $body));
            } catch (\Throwable $e) {
                Log::warning('回報回覆信寄不出去', ['feedback' => $feedback->id, 'error' => $e->getMessage()]);
                Feedback::whereKey($feedback->id)->where('replied_by', $admin->id)->where('replied_at', $claimAt)->update($before); // 放掉，還原成上一次的回覆

                return back()->with('status', sprintf('第 %d 則的回覆信寄不出去，請稍後再試。', $feedback->id))->withInput();
            }
        }

        $feedback->refresh();
        $feedback->forceFill(['reply_body' => $body, 'replied_via' => $via, 'replied_by' => $admin->id, 'replied_at' => $claimAt]);
        if ($feedback->status === 'open') {
            $feedback->forceFill(['status' => 'doing', 'handled_by' => $admin->id, 'handled_at' => now()]);
        }
        $feedback->save();

        return back()->with('status', sprintf('第 %d 則已經用%s回覆了。', $feedback->id, Feedback::REPLY_VIA[$via]));
    }

    public function screenshot(Feedback $feedback): Response
    {
        abort_unless($feedback->screenshot_path && Storage::disk('avatars')->exists($feedback->screenshot_path), 404);

        return response(Storage::disk('avatars')->get($feedback->screenshot_path), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function filters(Request $request): array
    {
        $f = $request->validate([
            'show' => ['nullable', Rule::in(['todo', 'done', 'all'])],
            'kind' => ['nullable', Rule::in(array_keys(Feedback::KINDS))],
            'user' => ['nullable', 'integer', 'min:1'],
        ]);
        $f['show'] ??= 'todo';

        return $f;
    }

    private function query(array $f): Builder
    {
        return Feedback::query()
            ->when($f['show'] === 'todo', fn ($q) => $q->whereIn('status', ['open', 'doing']))
            ->when($f['show'] === 'done', fn ($q) => $q->where('status', 'done'))
            ->when($f['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($f['user'] ?? null, fn ($q, $u) => $q->where('user_id', $u));
    }

    // 會員寫的內容如果用 = + - @ 開頭，Excel 會當成公式執行：前面加一個 '
    private static function csvSafe(string $s): string
    {
        return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    }
}
