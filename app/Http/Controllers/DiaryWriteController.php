<?php

namespace App\Http\Controllers;

use App\Models\Diary;
use App\Models\DiaryDraft;
use App\Support\AvatarImage;
use App\Support\Points;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

// 寫心情日記、改日記、刪日記：只有作者本人可以（別人一律 404，不讓人知道這篇存在）
class DiaryWriteController extends Controller
{
    // ?kind=prayer：動態牆「寫代禱事項」按鈕進來，預先勾「這是代禱」
    public function create(Request $request): View
    {
        // 今天存過草稿就帶進來（只有本人、只留當天）
        $isPrayer = $request->query('kind') === 'prayer';
        $draft = DiaryDraft::todayFor($request->user(), DiaryDraft::kindOf($isPrayer));

        return view('diaries.form', [
            'diary' => new Diary(['visibility' => $draft?->visibility ?? 'public', 'is_prayer' => $isPrayer, 'title' => $draft?->title, 'body' => $draft?->body]),
            'draft' => $draft,
            'draftToken' => Str::random(32),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $image = $this->imageFromRequest($request); // 先轉檔、存好照片：讀不出來或存不進去就整篇不存，免得日記存了、照片沒了
        $diary = $request->user()->diaries()->create($data + ['published_on' => now()->toDateString()]);
        $this->saveImage($diary, $image);
        Points::daily($request->user(), 'diary'); // 寫心情日記 +3，一天算一次
        // 發佈了：這一種的草稿清掉（同一張表單存過的另一種也清）
        $token = (string) $request->input('draft_token', '');
        DiaryDraft::query()->where('user_id', $request->user()->id)
            ->where(fn ($q) => $q->where('kind', DiaryDraft::kindOf((bool) $diary->is_prayer))
                ->when($token !== '', fn ($q2) => $q2->orWhere('form_token', $token)))
            ->delete();

        return redirect()->route('diaries.show', $diary)->with('status', '日記發表了。')->with('diary_saved', 'published');
    }

    public function edit(Request $request, Diary $diary): View
    {
        $this->authorizeOwner($request, $diary);

        return view('diaries.form', ['diary' => $diary]);
    }

    public function update(Request $request, Diary $diary): RedirectResponse
    {
        $this->authorizeOwner($request, $diary);
        $data = $this->validated($request);
        $image = $this->imageFromRequest($request);
        $diary->update($data);
        if ($image !== null) {
            $this->saveImage($diary, $image);
        } elseif ($request->boolean('remove_image')) {
            $this->deleteImage($diary);
        }

        return redirect()->route('diaries.show', $diary)->with('status', '日記改好了。')->with('diary_saved', 'updated');
    }

    public function destroy(Request $request, Diary $diary): RedirectResponse
    {
        $this->authorizeOwner($request, $diary);
        $this->deleteImage($diary);
        $diary->delete(); // 禱告、留言跟著刪（cascade）

        return redirect()->route('diaries.index', ['mine' => 1])->with('status', '日記刪掉了。');
    }

    // ── 草稿（熊叔叔 2026-12-01：寫心情日記／代禱也要即時儲存，發佈前是草稿，只留當天）──
    // 即時存檔（public/js/autosave.js）整張表單 PATCH 過來：存成這位會員「這一種」的草稿。照片不存。
    public function patchDraft(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', new \App\Rules\LuMax(150), 'max:' . \App\Models\Diary::TITLE_MAX_CHARS],
            'body' => ['nullable', 'string', new \App\Rules\LuMax(10000)],
            'visibility' => ['nullable', 'in:public,private'],
            'is_prayer' => ['nullable', 'boolean'],
            'draft_token' => ['nullable', 'string', 'alpha_num', 'max:40'],
        ], ['title.max' => '標題的表情太多了，請少放幾個。'], ['title' => '標題', 'body' => '內文', 'visibility' => '誰看得到']);

        $user = $request->user();
        $kind = DiaryDraft::kindOf($request->boolean('is_prayer'));
        $title = trim((string) ($data['title'] ?? ''));
        $body = \App\Support\LuEmoji::normalize($data['body'] ?? '');
        $token = (string) ($data['draft_token'] ?? '');

        // 同一張表單改了類型（心情日記 ↔ 需要代禱）：另一種那份如果是這張表單存的，跟著清掉，不留兩份一樣的
        if ($token !== '') {
            DiaryDraft::query()->where('user_id', $user->id)->where('kind', '!=', $kind)->where('form_token', $token)->delete();
        }

        if ($title === '' && trim($body) === '') { // 全部清空＝不要這份草稿了
            DiaryDraft::query()->where('user_id', $user->id)->where('kind', $kind)->delete();

            return response()->json(['ok' => true, 'draft' => false]);
        }

        // 剛按「發佈」時，還在路上的最後一次自動存檔可能比發佈晚到：內容跟兩分鐘內發的那篇一樣就不要再存成草稿
        $justPublished = $user->diaries()->where('created_at', '>=', now()->subMinutes(2))
            ->where('title', $title)->where('body', $body)->exists();
        if ($justPublished) {
            return response()->json(['ok' => true, 'draft' => false]);
        }

        $write = function () use ($user, $kind, $title, $body, $data, $token): void {
            $draft = DiaryDraft::query()->where('user_id', $user->id)->where('kind', $kind)->first() ?? new DiaryDraft(['kind' => $kind]);
            $draft->forceFill(['user_id' => $user->id]);
            $draft->fill(['title' => $title, 'body' => $body, 'visibility' => $data['visibility'] ?? 'public', 'form_token' => $token]);
            $draft->updated_at = now(); // 內容沒變也要更新時間（「只留當天」看的是最後一次存的時間）
            $draft->save();
        };
        try {
            $write();
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // 兩個請求同時到（寫心情日記頁＋首頁對話框、或兩台裝置）：另一個先建好了，這一個改成更新它（小布 2026-12-02 審查）
            $write();
        }

        return response()->json(['ok' => true, 'draft' => true]);
    }

    // 「丟掉草稿」按鈕
    public function destroyDraft(Request $request): RedirectResponse
    {
        $kind = $request->input('kind') === 'prayer' ? 'prayer' : 'diary';
        DiaryDraft::query()->where('user_id', $request->user()->id)->where('kind', $kind)->delete();

        return redirect()->route('diaries.create', $kind === 'prayer' ? ['kind' => 'prayer'] : [])->with('status', '草稿丟掉了。');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', new \App\Rules\LuMax(150), 'max:' . \App\Models\Diary::TITLE_MAX_CHARS],
            'body' => ['required', 'string', new \App\Rules\LuMax(10000)],
            'visibility' => ['required', 'in:public,private'],
            'is_prayer' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=200,min_height=200,max_width=6000,max_height=6000'],
            'remove_image' => ['nullable', 'boolean'],
        ], [
            'image.mimes' => '請選 JPG、PNG 或 WebP 的照片。',
            'image.max' => '照片太大了，請選 5MB 以下的。',
            'image.dimensions' => '照片的寬、高要在 200～6000 像素之間。',
            'title.max' => '標題的表情太多了，請少放幾個。',
        ], ['title' => '標題', 'body' => '內容', 'visibility' => '誰看得到', 'is_prayer' => '代禱', 'image' => '照片']);

        return [
            'title' => $data['title'],
            'body' => \App\Support\LuEmoji::normalize($data['body']),
            'visibility' => $data['visibility'],
            'is_prayer' => $request->boolean('is_prayer'),
        ];
    }

    // 日記附圖：轉成 JPEG 存好，回儲存路徑；沒有附圖回 null
    private function imageFromRequest(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }
        try {
            $jpeg = AvatarImage::fit($request->file('image')->getRealPath(), 1200);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['image' => '這個檔案讀不出來，請換一張照片試試看。']);
        }
        $path = Str::random(40) . '.jpg';
        if (! \App\Support\PhotoStore::save($path, $jpeg)) {
            throw ValidationException::withMessages(['image' => '照片沒有存好，日記也先不存。請過一會兒再試一次。']);
        }

        return $path;
    }

    // 換照片：舊檔刪掉。不用審核（熊叔叔 10/29「1B」），狀態直接是 approved
    private function saveImage(Diary $diary, ?string $path): void
    {
        if ($path === null) {
            return;
        }
        $old = $diary->image_path;
        $diary->forceFill(['image_path' => $path, 'image_status' => 'approved', 'image_updated_at' => now()])->save();
        if ($old && $old !== $path) {
            \App\Support\PhotoStore::delete($old, 'diary_image_replace', (int) $diary->user_id);
        }
    }

    private function deleteImage(Diary $diary): void
    {
        if ($diary->image_path) {
            \App\Support\PhotoStore::delete($diary->image_path, 'diary_image_delete', (int) $diary->user_id);
            $diary->forceFill(['image_path' => null, 'image_status' => '', 'image_updated_at' => now()])->save();
        }
    }

    // 刪除前先確認一次（大會現場展示時避免誤刪）
    public function confirmDestroy(Request $request, Diary $diary): View
    {
        $this->authorizeOwner($request, $diary);

        return view('diaries.delete', ['diary' => $diary]);
    }

    private function authorizeOwner(Request $request, Diary $diary): void
    {
        abort_unless($diary->isOwnedBy($request->user()), 404);
    }
}
