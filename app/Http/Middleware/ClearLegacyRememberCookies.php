<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// 開站清舊站「記住我」明碼 cookie（熊叔叔 12/27 裁示甲；小秘 1a2b71adad49e004 第 4 點）
// 舊站 member/login.php 勾「記住我」會 setcookie('cookieemail'／'cookiepassword', 明碼 email／密碼, 60 天)，
// 沒給 path、domain：只屬於當時的主機、path 是 /（登入表單在根目錄 index.php 的 ?member=login）。
// 新站接手 loveuno.com 後瀏覽器每次請求都還會送上明碼密碼：請求帶著，就回同名、同 path、不帶 domain 的過期 Set-Cookie。
// - 放全域最外層：404、/up、維護模式 503 也清；而且要在 web 群組的 EncryptCookies 之前看（它解不開會把值設成 null）。
// - 這兩個名字不要加進 encryptCookies except：解不開＝程式裡永遠拿不到明碼密碼。
// - 只在請求帶著時才送，平常的回應不多一個標頭。
// - www.loveuno.com 開站後由 nginx 直接 301，不會進到這裡：www 的舊 cookie 要在 nginx www 區塊另外清（見 PR 說明）。
class ClearLegacyRememberCookies
{
    public const NAMES = ['cookieemail', 'cookiepassword'];

    public function handle(Request $request, Closure $next): Response
    {
        $present = array_values(array_filter(self::NAMES, fn (string $n) => $request->cookies->has($n)));

        $response = $next($request);

        foreach ($present as $name) {
            $response->headers->clearCookie($name, '/', null, false, false);
        }

        return $response;
    }
}
