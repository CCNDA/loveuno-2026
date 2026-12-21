<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// 公測站整站不給搜尋引擎收錄（小秘 12/21 SEO 檢查：beta 全開，會跟正式站搶收錄；Asana 1221726758472964 第 1 項）
// .env SEO_NOINDEX=true → 每個回應（含 404、轉址、/up）都帶 X-Robots-Tag: noindex, nofollow。
// 用回應標頭不用 robots.txt Disallow：Disallow 只是不爬，已經被收的頁面不會掉；noindex 要被爬到才會生效。
// 正式站不設＝關，1/1 上線那天不用改程式；改 .env 後 php artisan config:cache。
class NoIndex
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (config('loveuno.seo_noindex')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
