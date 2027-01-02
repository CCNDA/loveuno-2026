<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\TaiwanBibleLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 台灣聖經網登入（D-10）。流程與檢查都在 App\Support\TaiwanBibleLogin，這裡只管 session 與導頁。
class TaiwanBibleController extends Controller
{
    /**
     * 台灣聖經網的入口：vm05 loveuno.jsp 用 GET 302 導到 https://www.loveuno.com/index.php?tbt=…（這是正式主路，
     * 不是過渡期；小布審 1b200e4 ②），新站看到的是 GET /?tbt=（HomeController 轉來，同名限流 tbt-entry）。
     * 表單送來的走 hop() → enter()，最後也到這裡。
     */
    public function entry(Request $request): RedirectResponse|View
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
            $me = $request->user();
            if ($me && (int) $me->id !== (int) $r['login']->id) {
                // 原本登入別人：不自動切換（小布複審 73f3ed2 第 1 點：登入 CSRF，攻擊者用自己綁好的連結就能把受害者換成攻擊者帳號；
                // 登出還會換掉受害者的 remember_token）。不動 session、不登出，只說目前登入誰；要換就自己按登出（登出那一步才清 session）
                TaiwanBibleLogin::log('login_other_user_signed_in');

                return view('auth.taiwanbible-signed-in', ['tbtU' => $r['u'], 'me' => $me, 'mode' => 'switch']);
            }
            if ($me) { // 已經是這個人：不用再登入
                return self::go('home');
            }
            TaiwanBibleLogin::markLogin($r['u'], $r['login']);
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

    /**
     * 台灣聖經網用表單送過來（POST / 或 /auth/taiwanbible，欄位 tbt）。從別的網站送表單，瀏覽器不帶本站的登入 cookie，
     * 直接處理會看不出「已經登入別人」，就把人換成另一個帳號。所以這裡不驗、不登入、不開 session，只回一頁由本站自己再送一次，
     * 那一次就帶得到 cookie。代碼只放在表單裡，不進網址。
     */
    public function hop(Request $request): RedirectResponse|Response
    {
        $token = $request->post('tbt');
        if (! is_string($token) || strlen($token) > TaiwanBibleLogin::MAX_LEN || ! preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token)) {
            TaiwanBibleLogin::log('reject_format');

            return self::go('home');
        }

        return response()->view('auth.taiwanbible-hop', ['tbt' => $token])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'same-origin') // 不可以用 no-referrer：下一步的 Origin 會變成 null
            ->header('X-Frame-Options', 'DENY') // 這頁會自動送出，不讓別的網站放進框裡
            ->header('Content-Security-Policy', "frame-ancestors 'none'");
    }

    /** 中轉頁送來的：只收本站自己送的表單 */
    public function enter(Request $request): RedirectResponse|View
    {
        $site = $request->header('Sec-Fetch-Site');
        // 舊瀏覽器沒有 Sec-Fetch-Site，改看 Origin
        if ($site !== null ? $site !== 'same-origin' : $request->header('Origin') !== $request->getSchemeAndHttpHost()) {
            TaiwanBibleLogin::log('reject_cross_site');

            return self::go('home');
        }

        return $this->entry($request);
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
            return view('auth.taiwanbible-signed-in', ['tbtU' => $p['u'], 'me' => $me, 'mode' => 'bind']);
        }

        return view('auth.taiwanbible-bind', ['tbtU' => $p['u'], 'tbtK' => $p['k']]);
    }

    public function unlink(Request $request): RedirectResponse
    {
        $n = TaiwanBibleLogin::unlink($request->user());

        return redirect()->route('center.account')->with('status', $n > 0 ? '已解除台灣聖經網帳號綁定。' : '您沒有綁定台灣聖經網帳號。');
    }
}
