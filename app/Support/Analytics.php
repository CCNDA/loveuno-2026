<?php

namespace App\Support;

use Illuminate\Http\Request;

// Google Analytics 4（熊叔叔 2027-01-01：「愛諾園GA是不是沒搬過來」「要儘快，不然沒辦法計算流量」）。用舊站同一個評估 ID，數字接得上。
// 新站網址裡有會員編號、重設密碼和認證信的連結，頁面標題有暱稱：送給 Google 的網址和標題都先換成固定的字，不送原本的。
class Analytics
{
    // 網址本身就是鑰匙的頁（重設密碼、各種認證信連結）：整頁不載入。路由帶 {token}、{hash} 的也一律不載入（secret()）
    public const SECRET_ROUTES = ['password.reset', 'verification.verify', 'email.change.confirm', 'verify.job.confirm', 'verify.job.confirm.store'];

    // 來源參數只送這張清單裡有的值，要完全一樣；其他值、其他參數（搜尋的字、廣告點擊編號…）整個不送：
    // 網址是誰都能改的，自由文字可能帶到暱稱、編號、信箱。清單照 2026-12 存取紀錄裡真的有人用的；新活動要用新的值就加在這裡
    public const CAMPAIGN = [
        'utm_source' => ['ccnda', 'CCNDA', 'gam', 'nien.com', 'line@ccnda', 'line', 'facebook', 'fb', 'instagram', 'google', 'chatgpt.com', 'newsletter', 'discord'],
        'utm_medium' => ['banner', 'line', 'social', 'email', 'referral', 'cpc', 'qrcode', 'nien.com', '工作報告201706', '工作報告201802'],
        'utm_campaign' => ['lu-appeal-2026', 'nien.com', '官方@LINE服務項目'],
    ];

    /** 這一頁要給 GA 的設定；null＝這一頁不載入（不是正式站、後台、帶鑰匙的網址、找不到的頁） */
    public static function config(Request $request): ?array
    {
        $id = (string) config('services.ga4.id');
        $route = $request->route();
        $name = $route?->getName();
        if ($id === '' || ! app()->environment('production') || config('loveuno.seo_noindex')
            || $name === null || str_starts_with($name, 'admin.') || self::secret($name, $route->parameterNames())) {
            return null;
        }
        // 路徑用路由的樣板組，{user}、{note}、{story} 這種編號一律是 id，不拿網址上的字
        $path = '/' . trim((string) preg_replace('/\{[^}]+\}/', 'id', $route->uri()), '/');
        // 標題只有固定的公開頁送真的；有編號的頁（見證的標題可能有名字）、會員頁都送路徑
        $fixedTitle = in_array($name, Seo::PUBLIC_ROUTES, true) && $route->parameterNames() === [];
        $query = [];
        foreach (self::CAMPAIGN as $key => $allowed) {
            $value = $request->query($key);
            if (is_string($value) && in_array($value, $allowed, true)) {
                $query[$key] = $value;
            }
        }

        return [
            'id' => $id,
            'page_location' => Seo::base() . $path . ($query === [] ? '' : '?' . http_build_query($query)),
            'page_title' => $fixedTitle ? null : $path, // null＝用頁面本來的標題
        ];
    }

    /** @param list<string> $params */
    private static function secret(string $name, array $params): bool
    {
        return in_array($name, self::SECRET_ROUTES, true) || array_intersect($params, ['token', 'hash']) !== [];
    }
}
