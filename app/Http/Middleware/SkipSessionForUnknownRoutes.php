<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// 沒有任何路由對得上的網址（routes/web.php 最後那條 fallback）：
// 只有「已經帶著 session cookie」的請求才往下跑 session（這樣已登入的人看到的 404 頁首還是登入狀態）；
// 沒帶 cookie 的直接 404，不開 session。session 存在資料庫，不這樣做的話掃描器每打一次 /wp-login.php 之類的網址，
// sessions 表就多一列、多一次寫入（小布 2026-12-02 審查）。要排在 web 群組的最前面（StartSession 之前）。
class SkipSessionForUnknownRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route()?->isFallback && ! $request->hasCookie(config('session.cookie'))) {
            abort(404);
        }

        return $next($request);
    }
}
