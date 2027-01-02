<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Support\PhotoStore;
use App\Support\Points;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 管理員審核大頭照（只有 is_admin 的帳號進得來）。通過才換上去，不通過維持原狀（熊叔叔 2027-01-02 TG）。日記附圖不用審核（熊叔叔 10/29「1B」）
class PhotoReviewController extends Controller
{
    public function index(): View
    {
        return view('admin.photos', ['pending' => Profile::with('user:id,name')->where('photo_review_status', 'pending')->orderBy('photo_review_at')->get()]);
    }

    public function decide(Request $request, Profile $profile): RedirectResponse
    {
        // 沒帶 decision（不是按按鈕送出）要明說，不能看起來像「通過了」（小布 0.4.0 複測觀察）
        $data = $request->validateWithBag('p' . $profile->user_id, [
            'decision' => ['required', 'in:approve,reject'],
            'photo' => ['required', 'string'], // 管理員看到的是哪一張（photo_review_path）
            'reason' => ['nullable', 'required_if:decision,reject', Rule::in(Profile::PHOTO_REJECT_REASONS)],
        ], [
            'decision.required' => '請按「通過」或「不通過」其中一個按鈕。',
            'decision.in' => '請按「通過」或「不通過」其中一個按鈕。',
            'photo.required' => '找不到要審核的是哪一張，請重新整理頁面再審。',
            'reason.required_if' => '不通過要選一個理由（會員看得到）。',
        ], ['reason' => '不通過的理由']);
        $approve = $data['decision'] === 'approve';

        // 鎖住這一列再看：會員可能正好在換照片、收回，或別的管理員正好也在審
        $remove = DB::transaction(function () use ($profile, $data, $approve) {
            $p = Profile::lockForUpdate()->findOrFail($profile->user_id);
            // 管理員打開頁面之後，會員又換了照片或收回：不能讓「通過」套到沒看過的那張
            if ($p->photo_review_status !== 'pending' || ! hash_equals((string) $p->photo_review_path, $data['photo'])) {
                return false;
            }
            if ($approve) {
                $old = $p->photo_path;
                $p->forceFill(['photo_path' => $p->photo_review_path, 'photo_status' => 'approved', 'photo_updated_at' => now(),
                    'photo_review_path' => null, 'photo_review_status' => '', 'photo_review_reason' => '', 'photo_review_at' => null])->save();

                return [$old, 'photo_replace'];
            }
            $old = $p->photo_review_path;
            $p->forceFill(['photo_review_path' => null, 'photo_review_status' => 'rejected', 'photo_review_reason' => $data['reason'], 'photo_review_at' => now()])->save();

            return [$old, 'admin_photo_reject'];
        });
        $name = $profile->user->name;
        if ($remove === false) {
            return redirect()->route('admin.photos')->with('status', sprintf('%s 的大頭照剛剛有變動（換了一張、收回，或已經審過），請重新看過再決定。', $name));
        }
        // 先改資料再刪檔。通過：刪被換下來的舊照片；不通過：刪沒通過的那張，不留在主機上
        PhotoStore::delete($remove[0], $remove[1], (int) $profile->user_id);
        if ($approve) {
            Points::checkTasks($profile->user->fresh()); // 大頭照通過審核 +20
        }

        return redirect()->route('admin.photos')->with('status', $approve
            ? sprintf('%s 的大頭照通過了，已經換上去。', $name)
            : sprintf('%s 的大頭照不通過（%s），站上維持原狀。', $name, $data['reason']));
    }
}
