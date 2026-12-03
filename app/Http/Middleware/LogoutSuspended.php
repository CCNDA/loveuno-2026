<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

// 停權的帳號：已經登入的（包括「記住我」）下一個請求就登出。登入頁另外擋（LoginController）。
// 2026-11-26 小芯（小布審查）：註銷的帳號也一樣（手機、別台電腦還登入著的話，不然還能補發日記、留言）。
class LogoutSuspended
{
    public const MESSAGE = '很抱歉，這個帳號已經被停權了。有問題請用「聯絡我們」跟我們聯繫。';

    // 停用（帳號有問題）：熊叔叔 12/1 TG「對方登入要顯示帳號有問題請聯繫我們」。原因只給後台看，這裡不帶原因。
    public const MESSAGE_HOLD = '您的帳號有問題，請用「聯絡我們」與我們聯繫。';

    public const DELETED_MESSAGE = '這個帳號已經註銷了。有問題請用「聯絡我們」跟我們聯繫。';

    public static function messageFor(\App\Models\User $user): string
    {
        return $user->isOnHold() ? self::MESSAGE_HOLD : self::MESSAGE;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && ($user->suspended_at !== null || $user->deleted_at !== null)) {
            // 註銷的優先（註銷時帳號可能同時是停權／停用中）
            $message = $user->deleted_at !== null ? self::DELETED_MESSAGE : self::messageFor($user);
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->route('login')->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
