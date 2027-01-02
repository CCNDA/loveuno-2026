<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LogoutNotInvited;
use App\Http\Middleware\LogoutSuspended;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:100'],
            'password' => ['required', 'string', 'max:200'],
        ], [], ['email' => '電子郵件', 'password' => '密碼']);

        // 同一個 email＋IP 一分鐘最多錯 5 次；同一個 IP 不管換幾個 email，一分鐘最多錯 20 次
        $key = Str::lower($data['email']) . '|' . $request->ip();
        $ipKey = 'ip|' . $request->ip();
        foreach ([[$key, 5], [$ipKey, 20]] as [$k, $max]) {
            if (RateLimiter::tooManyAttempts($k, $max)) {
                throw ValidationException::withMessages([
                    'email' => sprintf('嘗試太多次了，請 %d 秒後再試。', RateLimiter::availableIn($k)),
                ]);
            }
        }

        $credentials = ['email' => Str::lower($data['email']), 'password' => $data['password']];
        // 固定花一樣久：email 不存在時不會跑雜湊，回得比較快，可以被拿來猜哪些 email 有註冊
        $ok = (new Timebox)->call(fn () => Auth::attempt($credentials, $request->boolean('remember')), 300_000);
        if (! $ok) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 60);
            // 不說是 email 錯還是密碼錯，避免被拿來試哪些 email 有註冊
            throw ValidationException::withMessages(['email' => '電子郵件或密碼不正確。']);
        }

        // 停權的帳號不能登入：舊站搬來的停權會員（feat/migrate）和後台停權（D-02，熊叔叔 11/2 TG「只做停權」）都是 suspended_at。
        // 只在密碼對的時候才說，不會被拿來試帳號；訊息跟中途被停權登出（LogoutSuspended）同一句
        if ($request->user()->suspended_at !== null) {
            $suspendedMessage = LogoutSuspended::messageFor($request->user()); // 停用／停權兩種文字
            Auth::logout();
            throw ValidationException::withMessages(['email' => $suspendedMessage]);
        }

        // 公測邀請制：名單外的帳號密碼對也不能登入（只在密碼對時才說，不會被拿來試帳號；訊息跟中途登出同一句）
        if (LogoutNotInvited::blocks($request->user())) {
            Auth::logout();
            throw ValidationException::withMessages(['email' => LogoutNotInvited::MESSAGE]);
        }

        RateLimiter::clear($key);
        // 台灣聖經網單一登入（D-10）：從綁定頁送來（帶一次性綁定碼 tbt_k＋勾確認）才綁；一般登入只清掉待綁定、不綁
        $tbtMessage = \App\Support\TaiwanBibleLogin::bindPending(
            $request->user(),
            $request->boolean('tbt_confirm') ? $request->input('tbt_k') : null,
        );
        $request->session()->regenerate();
        // last_login_at、清掉久未登入隱藏：在 Login 事件做（User::markLoggedIn），「記住我」自動登入也會記到
        $request->session()->put('script', $request->user()->script ?: 'hant'); // 帳號設定的「顯示語言」

        $to = redirect()->to(self::safeIntended($request) ?? route('home'));

        return $tbtMessage !== '' ? $to->with('status', $tbtMessage) : $to;
    }

    /**
     * 登入前「本來要去的網址」，只收一般網頁。
     * 2026-12-15 會員反映（熊叔叔 TG）：好幾次登入後畫面變成自己發過的照片。
     * 原因：登入過期的頁面還開著時，瀏覽器載入日記圖片、大頭照這種 <img>，被 auth 擋下來也會記成「本來要去的網址」，
     * 登入後 redirect()->intended() 就把整個畫面導到那張圖（正式站 log：登入後第一個請求是 /diaries/N/image 有 4 次）。
     * 圖片、截圖、匯出這種回傳檔案的網址不算，回心情日記牆。
     */
    private const NOT_PAGES = [
        'diaries.image', 'photos.show', 'album.show', 'love-stories.photo', 'bible.verse',
        'admin.verifications.photo', 'admin.feedback.screenshot', 'admin.reports.screenshot', 'admin.feedback.export',
    ];

    public static function safeIntended(Request $request): ?string
    {
        $url = $request->session()->pull('url.intended');
        if (! is_string($url) || $url === '') {
            return null;
        }
        if (parse_url($url, PHP_URL_HOST) !== $request->getHost()) {
            return null;   // 不是本站
        }
        try {
            $route = app('router')->getRoutes()->match(Request::create($url, 'GET'));
        } catch (\Throwable) {
            return null;   // 對不到任何路由（或不是本站）就不跟
        }
        $name = (string) $route->getName();

        return $name === '' || in_array($name, self::NOT_PAGES, true) ? null : $url;
    }

    public function destroy(Request $request): RedirectResponse
    {
        // 這台裝置在這次登入開的推播：登出就刪掉
        $ids = (array) $request->session()->get('push_subscription_ids', []);
        if ($ids && $request->user()) {
            \App\Models\PushSubscription::whereIn('id', $ids)->where('user_id', $request->user()->id)->delete();
        }
        // 這台裝置更早的登入開的推播（登入過期後重登，session 不記得）：sw-update.js 登出時把這台的 endpoint 帶來（小雙 12/21 審查）
        $ep = $request->input('push_endpoint');
        if ($request->user() && is_string($ep) && $ep !== '' && strlen($ep) <= 1000) {
            \App\Models\PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $ep))->delete();
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('status', '已經登出了。');
    }
}
