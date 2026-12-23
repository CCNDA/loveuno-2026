<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Notifications\ContactReplied;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

// 管理員看「聯絡我們」的來信（信也會寄到 support@loveuno.com；這裡是備份、標記處理過了沒）
// D-07：也可以直接在這裡回信給對方（熊叔叔 2026-12-12 TG 選甲；Asana 1221669052500519）
class ContactReviewController extends Controller
{
    public function index(): View
    {
        return view('admin.contacts', [
            'open' => ContactMessage::with('replier')->whereNull('handled_at')->orderBy('created_at')->get(),
            'done' => ContactMessage::with('replier')->whereNotNull('handled_at')->orderByDesc('handled_at')->limit(20)->get(),
        ]);
    }

    public function handle(ContactMessage $message): RedirectResponse
    {
        $message->forceFill(['handled_at' => now()])->save();

        return redirect()->route('admin.contacts')->with('status', sprintf('第 %d 封標成處理過了。', $message->id));
    }

    public function reply(Request $request, ContactMessage $message): RedirectResponse
    {
        $data = $request->validate(
            ['reply' => ['required', 'string', 'max:1000']],
            ['reply.required' => '請輸入回信的內容。', 'reply.max' => '回信最多 1000 個字。'],
        );
        $body = trim($data['reply']);
        if ($body === '') {
            return back()->withErrors(['reply' => '請輸入回信的內容。'])->withInput();
        }

        // 一封只回一次（小布 12/23 審查：兩位管理員同時開頁、或等寄信時連按兩下，會寄出好幾封、後面的蓋掉前面的紀錄）。
        // 先「搶」這封：只有 replied_at 還是空的才寫得進去，兩個請求同時到也只有一個搶得到；寄不出去再放掉。
        $admin = $request->user();
        $claimed = ContactMessage::whereKey($message->id)->whereNull('replied_at')
            ->update(['replied_at' => now(), 'replied_by' => $admin->id]);
        if ($claimed === 0) {
            $message->refresh()->load('replier');

            return redirect()->route('admin.contacts')->with('status', sprintf(
                '第 %d 封已經由 %s 在 %s 回過信了，這次沒有寄出。',
                $message->id,
                $message->replier?->name ?? '（已移除的管理員）',
                $message->replied_at?->shown()->format('Y/n/j H:i') ?? '剛剛',
            ));
        }

        try {
            Notification::route('mail', $message->email)->notify(new ContactReplied($message, $body));
        } catch (\Throwable $e) {
            Log::warning('聯絡我們回信寄不出去', ['contact' => $message->id, 'error' => $e->getMessage()]);
            ContactMessage::whereKey($message->id)->where('replied_by', $admin->id)->whereNull('reply_body')
                ->update(['replied_at' => null, 'replied_by' => null]);

            return back()->with('status', sprintf('第 %d 封的回信寄不出去，請稍後再試。', $message->id))->withInput();
        }

        $message->refresh();
        $message->forceFill(['reply_body' => $body]);
        if ($message->handled_at === null) {
            $message->forceFill(['handled_at' => now()]); // 回了信就算處理過了
        }
        $message->save();

        return redirect()->route('admin.contacts')->with('status', sprintf('第 %d 封已經回信到 %s 了。', $message->id, $message->email));
    }
}
