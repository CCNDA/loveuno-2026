<?php

namespace App\Support;

use Illuminate\Http\Request;

// 搜尋引擎相關（小秘 12/21 SEO 檢查；Asana 1221726758472964 第 2、4 項）
// - NOINDEX_ROUTES：登入、註冊、忘記密碼、回饋這類頁，正式站也不給收錄（NoIndex 中介層照路由名稱加 X-Robots-Tag）
// - PUBLIC_ROUTES：公開、可收錄的頁：輸出 canonical，sitemap.xml 也只列這些
// - page()／jsonLd()：各頁標題描述、OG、JSON-LD（第 3、5 項），文案集中在 config/seo.php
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

    // 這一頁在 config/seo.php 的文案（title／description／name）；沒有就 null
    public static function page(Request $request): ?array
    {
        $name = $request->route()?->getName();

        return $name === null ? null : (config('seo.pages')[$name] ?? null); // 路由名稱有「.」，不能用 config 的點號路徑
    }

    public static function ogImage(): string
    {
        return config('seo.og_image') ?: self::asset('images/app/icon-512.png');
    }

    // 對外網址（OG、JSON-LD）跟 canonical 一樣用 APP_URL，不跟 request 的主機走（小布 12/24 審）
    public static function url(string $route, mixed $params = []): string
    {
        return self::base().route($route, $params, false);
    }

    public static function asset(string $path): string
    {
        return self::base().'/'.ltrim($path, '/');
    }

    // 舊資料標題可能有壞的 UTF-8：JSON_INVALID_UTF8_SUBSTITUTE 換成 U+FFFD，不讓整頁 500
    // JSON-LD：JSON_HEX_TAG 把 < > 換成 \u003C \u003E，標題裡有「</script>」也關不掉這個 script（見證標題是會員寫的）
    public static function jsonLd(array $data): string
    {
        return '<script type="application/ld+json">'
            .json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            .'</script>';
    }

    public static function publisher(): array
    {
        return ['@type' => 'Organization', 'name' => config('seo.publisher'), 'logo' => self::asset('images/app/icon-512.png')];
    }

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
