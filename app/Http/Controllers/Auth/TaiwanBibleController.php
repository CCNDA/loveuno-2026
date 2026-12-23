<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\TaiwanBibleLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 台灣聖經網登入（D-10）。流程與檢查都在 App\Support\TaiwanBibleLogin，這裡只管 session 與導頁。
class TaiwanBibleController extends Controller
{
    /**
     * 台灣聖經網的入口：vm05 loveuno.jsp 用 GET 302 導到 https://www.loveuno.com/index.php?tbt=…（這是正式主路，
     * 不是過渡期；小布審 1b200e4 ②），新站看到的是 GET /?tbt=（HomeController 轉來，同名限流 tbt-entry）。
     * 也收 POST / 與 /auth/taiwanbible（欄位 tbt）。CSRF 例外在 bootstrap/app.php。
     */
    public function entry(Request $request): RedirectResponse
    {
        if ($request->isMethod('HEAD')) { // 連結預覽、檢查網址的機器人：直接導首頁，不驗、不用掉一次性 token
            return self::go('home');
        }
        $token = $request->isMethod('POST') ? $request->post('tbt') : $request->query('tbt'); // 不用 ->request->get()：送陣列會 400
        if (! $request->isMethod('POST')) {
            TaiwanBibleLogin::log('via_get');
        }
        $r = TaiwanBibleLogin::process($token);
        if (isset($r['login'])) {
            if (Auth::check() && Auth::id() !== $r['login']->id) { // 原本登入別人：先整個登出，不帶舊 session 的東西過去（小雙審 1b200e4 ②）
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            Auth::login($r['login']);
            $request->session()->regenerate();
            $request->session()->forget(TaiwanBibleLogin::SESSION_KEY);
            $request->session()->put('script', $r['login']->script ?: 'hant'); // 跟 LoginController::store 一樣：帳號設定的「顯示語言」

            return self::go('home');
        }
        if (isset($r['pending'])) {
            // 已經登入、這個 u 還沒綁：不登出（小布審 1b200e4 ③），綁定頁會說「您目前登入 X，要綁定請先登出」
            return self::go('taiwanbible.bind');
        }

        return self::go('home');
    }

    // 用相對路徑導頁：台灣聖經網打的是 /index.php，Laravel 會把 /index.php 當網站根目錄，
    // redirect()->route() 會變成 /index.php/auth/taiwanbible/bind（2026-12-23 實打發現）
    private static function go(string $name): RedirectResponse
    {
        return redirect()->away(route($name, [], false));
    }

    public function bind(Request $request): View|RedirectResponse
    {
        $p = TaiwanBibleLogin::pending();
        if ($p === null) {
            return redirect()->route('home');
        }
        if ($me = $request->user()) { // 不替他登出：說清楚目前登入誰，要綁就自己登出、再從台灣聖經網連過來
            return view('auth.taiwanbible-signed-in', ['tbtU' => $p['u'], 'me' => $me]);
        }

        return view('auth.taiwanbible-bind', ['tbtU' => $p['u'], 'tbtK' => $p['k']]);
    }

    public function unlink(Request $request): RedirectResponse
    {
        $n = TaiwanBibleLogin::unlink($request->user());

        return redirect()->route('center.account')->with('status', $n > 0 ? '已解除台灣聖經網帳號綁定。' : '您沒有綁定台灣聖經網帳號。');
    }
}
