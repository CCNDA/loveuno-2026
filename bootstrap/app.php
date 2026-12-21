<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 對不上任何路由、又沒帶 session cookie 的請求：直接 404，不開 session（要在 StartSession 之前，所以用 prepend）
        $middleware->web(prepend: [\App\Http\Middleware\SkipSessionForUnknownRoutes::class]);

        // 選了「简体」就把整頁 HTML 轉成簡體（熊叔叔 10/29「1 3 4 都要」的 3）
        $middleware->web(append: [\App\Http\Middleware\ConvertScript::class]);

        // 時區自動偵測（cookie tz 是 public/js/tz.js 寫的，不加密）
        $middleware->encryptCookies(except: ['tz']);
        $middleware->web(append: [\App\Http\Middleware\DisplayTimezone::class]);

        // 後台停權的帳號：已經登入的下一個請求就登出（要排在每日登入給點前面）
        $middleware->web(append: [\App\Http\Middleware\LogoutSuspended::class]);

        // 公測邀請制：名單外的帳號（管理員除外）已經登入的下一個請求就登出（config loveuno.beta_invite_only；熊叔叔 11/16 選乙）
        $middleware->web(append: [\App\Http\Middleware\LogoutNotInvited::class]);

        // 公測停寫開關：BETA_READONLY=1 時所有寫入請求回「公測暫停中」（登入、登出除外；熊叔叔 11/17 選甲）
        $middleware->web(append: [\App\Http\Middleware\BetaReadonly::class]);

        // 每日登入 +1 愛諾積點（記住我直接進來的也算）
        $middleware->web(append: [\App\Http\Middleware\AwardDailyLogin::class]);

        // registration.open：註冊沒開放（config loveuno.registration_open）就 404
        // admin：只有 is_admin 的帳號（審核大頭照）
        $middleware->alias([
            // once：同一人 10 秒內同內容重送只處理一次（熊叔叔 12/11 傳紙條連按兩次存兩則）
            'once' => \App\Http\Middleware\OnceSubmit::class,
            'admin' => function ($request, $next) {
                abort_unless($request->user()?->is_admin, 403);

                return $next($request);
            },
            // phone.verified：電郵驗證後還要手機認證才能用會員功能（熊叔叔 10/29「1A」）；超過 12 個月要重新認證（「2b照舊站」）
            'phone.verified' => function ($request, $next) {
                // 管理員不用過手機認證（熊叔叔 2026-12-02「手機認證要直接放行」：協助管理的協會帳號沒有認證過的手機）
                if ($request->user()?->is_admin) {
                    return $next($request);
                }
                if ($request->user() && \App\Support\Phone::expireIfDue($request->user())) {
                    return redirect()->route('phone.notice')->with('status', '您的手機認證已經超過 12 個月，請重新認證一次。');
                }
                if ($request->user() && $request->user()->phone_verified_at === null) {
                    return redirect()->route('phone.notice');
                }

                return $next($request);
            },
            // profile.completed：個人資料填完才算開通（熊叔叔 2026-12-21）；沒開通的人打會員頁一律導到個人資料頁（每次登入也一樣）
            'profile.completed' => function ($request, $next) {
                $u = $request->user();
                if ($u && ! \App\Support\Onboarding::done($u) && ! $request->routeIs(...\App\Support\Onboarding::ALLOWED_ROUTES)) {
                    if ($request->expectsJson()) {
                        abort(403, '請先填好個人資料。');
                    }

                    return \App\Support\Onboarding::nextRoute($u) === 'profile.edit'
                        ? redirect()->route('profile.edit')->with('status', '還差一步：請填好個人資料和自我介紹（標「必填」的都要填），帳號就開通了（會自動存檔）。')
                        : redirect()->route('profile.intro')->with('status', \App\Support\Onboarding::TO_INTRO_STATUS);
                }

                return $next($request);
            },
            'registration.open' => function ($request, $next) {
                abort_unless(config('loveuno.registration_open'), 404);

                return $next($request);
            },
        ]);

        // 測試站是 Cloudflare → cloudflared → nginx(127.0.0.1) → PHP，要信任本機轉來的 X-Forwarded-Proto，
        // 不然 Laravel 以為是 http，轉址會寫成 http://（小布 10/29 複測發現）。
        // 正式站的代理不同，用 TRUSTED_PROXIES 設定（逗號分隔）。
        $middleware->trustProxies(at: array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1')))));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // 沒登入被擋：只有「整頁瀏覽」才記成登入後要回去的網址（小布 12/15 審查建議，第一道）。
        // <img> 載圖送 Sec-Fetch-Dest: image，記下來的話登入後整個畫面會變成那張照片（會員反映、熊叔叔 12/15 TG）。
        // 舊瀏覽器不送這個標頭時照舊記，由 LoginController::safeIntended 的名單接手（第二道）。
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }
            $dest = (string) $request->headers->get('Sec-Fetch-Dest', '');
            if ($dest !== '' && $dest !== 'document') {
                return redirect()->to($e->redirectTo($request) ?? route('login'));
            }
            return null;
        });
    })->create();
