<?php

namespace App\Support;

use Illuminate\Http\Request;

// 搜尋引擎相關（小秘 12/21 SEO 檢查；Asana 1221726758472964 第 2、4 項）
// - NOINDEX_ROUTES：登入、註冊、忘記密碼、回饋這類頁，正式站也不給收錄（NoIndex 中介層照路由名稱加 X-Robots-Tag）
// - PUBLIC_ROUTES：公開、可收錄的頁：輸出 canonical，sitemap.xml 也只列這些
// - 網址一律用 APP_URL 組（公測站在代理後面，request 的 scheme 不一定是 https）
class Seo
{
    public const NOINDEX_ROUTES = [
        'login', 'register', 'register.sent', 'password.request', 'password.reset',
        'feedback.create', 'verification.verify', 'verify.job.confirm', 'script',
    ];

    public const PUBLIC_ROUTES = [
        'home', 'about', 'faq', 'contact', 'rules', 'terms', 'privacy',
        'love-stories.index', 'love-stories.show', 'news.index', 'news.show',
    ];

    // 真的有分頁的列表頁：canonical 只在這幾頁保留第 2 頁以後的 page（其他頁加 ?page=999 不能變成另一個網址；小雙 12/22 審）
    public const PAGINATED_ROUTES = ['love-stories.index', 'news.index'];

    public static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function noindexRoute(Request $request): bool
    {
        $name = $request->route()?->getName();

        return $name !== null && in_array($name, self::NOINDEX_ROUTES, true);
    }

    // 這一頁的 canonical：APP_URL＋路徑（不帶查詢字串；列表頁只保留第 2 頁以後的 page）；不是公開頁回 null（不輸出）
    public static function canonical(Request $request): ?string
    {
        $name = $request->route()?->getName();
        if ($name === null || ! in_array($name, self::PUBLIC_ROUTES, true)) {
            return null;
        }
        $path = trim($request->path(), '/');
        $url = self::base().($path === '' ? '/' : '/'.$path);
        $page = $request->query('page');
        if (in_array($name, self::PAGINATED_ROUTES, true) && is_string($page) && ctype_digit($page) && (int) $page > 1) {
            $url .= '?page='.(int) $page;
        }

        return $url;
    }
}
