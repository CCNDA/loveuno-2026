<?php

namespace App\Support;

use Illuminate\Http\Request;

// Google Analytics 4（熊叔叔 2027-01-01：「愛諾園GA是不是沒搬過來」「要儘快，不然沒辦法計算流量」）。用舊站同一個評估 ID，數字接得上。
// 新站網址裡有會員編號、重設密碼和認證信的連結，頁面標題有暱稱：送給 Google 的網址和標題都先換成固定的字，不送原本的。
class Analytics
{
    // 網址本身就是鑰匙的頁（重設密碼、各種認證信連結）：整頁不載入
    public const SECRET_ROUTES = ['password.reset', 'verification.verify', 'email.change.confirm', 'verify.job.confirm'];

    // 廣告、活動連結帶的來源參數：留著才知道人從哪裡來；其他參數（搜尋的字、回饋的來源頁…）都不送
    public const KEEP_QUERY = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'gbraid', 'wbraid', 'fbclid'];

    /** 這一頁要給 GA 的設定；null＝這一頁不載入（不是正式站、後台、帶鑰匙的網址、找不到的頁） */
    public static function config(Request $request): ?array
    {
        $id = (string) config('services.ga4.id');
        $route = $request->route();
        $name = $route?->getName();
        if ($id === '' || ! app()->environment('production') || config('loveuno.seo_noindex')
            || $name === null || str_starts_with($name, 'admin.') || in_array($name, self::SECRET_ROUTES, true)) {
            return null;
        }
        $public = in_array($name, Seo::PUBLIC_ROUTES, true);
        // 公開頁（公告、見證）送真的路徑；其他頁把 {user}、{note} 這種編號換成 id
        $path = '/' . trim($public ? $request->path() : (string) preg_replace('/\{[^}]+\}/', 'id', $route->uri()), '/');
        $query = array_filter($request->query(), fn ($v, $k) => in_array($k, self::KEEP_QUERY, true) && is_string($v) && mb_strlen($v) <= 200, ARRAY_FILTER_USE_BOTH);

        return [
            'id' => $id,
            'page_location' => Seo::base() . $path . ($query === [] ? '' : '?' . http_build_query($query)),
            'page_title' => $public ? null : $path, // null＝用頁面本來的標題
        ];
    }
}
