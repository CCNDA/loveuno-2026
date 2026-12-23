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
     * 台灣聖經網中間頁 POST 到 https://loveuno.com/index.php（新站看到的是 POST /）或 /auth/taiwanbible，欄位 tbt。
     * 過渡期也收 GET ?tbt=（舊站 1.3.32 同樣做法，log 記 via_get）。CSRF 例外在 bootstrap/app.php。
     */
    public function entry(Request $request): RedirectResponse
    {
        $token = $request->isMethod('POST') ? $request->post('tbt') : $request->query('tbt'); // 不用 ->request->get()：送陣列會 400
        if (! $request->isMethod('POST')) {
            TaiwanBibleLogin::log('via_get');
        }
        $r = TaiwanBibleLogin::process($token);
        if (isset($r['login'])) {
            Auth::login($r['login']);
            $request->session()->regenerate();
            $request->session()->forget(TaiwanBibleLogin::SESSION_KEY);

            return redirect()->route('home');
        }
        if (isset($r['pending'])) {
            if (Auth::check()) { // 已經登入別的帳號：先登出，綁定一定要在綁定頁重新輸入帳密
                $pending = $request->session()->get(TaiwanBibleLogin::SESSION_KEY);
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                $request->session()->put(TaiwanBibleLogin::SESSION_KEY, $pending);
            }

            return redirect()->route('taiwanbible.bind');
        }

        return redirect()->route('home');
    }

    public function bind(Request $request): View|RedirectResponse
    {
        $p = TaiwanBibleLogin::pending();
        if ($p === null || Auth::check()) {
            return redirect()->route('home');
        }

        return view('auth.taiwanbible-bind', ['tbtU' => $p['u'], 'tbtE' => $p['e'] ?? '', 'tbtK' => $p['k']]);
    }

    public function unlink(Request $request): RedirectResponse
    {
        $n = TaiwanBibleLogin::unlink($request->user());

        return redirect()->route('center.account')->with('status', $n > 0 ? '已解除台灣聖經網帳號綁定。' : '您沒有綁定台灣聖經網帳號。');
    }
}
