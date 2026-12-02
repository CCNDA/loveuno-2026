<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

// 已登入的人走到不存在的網址：404 頁的頁首要還是登入狀態（小布 11/14 回報：頁首變成「登入／註冊」像被登出）
// 原因：沒有對應路由的 404 不會跑 web 中介層（session），錯誤頁拿不到登入狀態 → routes/web.php 最後加 Route::fallback。
// 🔴 測試環境測不出原本的壞法：測試裡 session 是整個程式共用的一份，就算路由沒跑 StartSession，Auth 也讀得到
//    （下面第一個測試在還沒修之前也會過）。真正擋回歸的是 test_fallback_route_exists_and_uses_web_middleware；
//    實際行為要在測試站用真的 cookie 打一次不存在的網址確認（12/2 修前 has-side-menu 0、修後 1）。
class NotFoundKeepsLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_logged_in_member_still_sees_member_layout_on_unknown_url(): void
    {
        $u = User::factory()->create(['name' => '走錯路的人']);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        $html = $this->withSession([Auth::guard('web')->getName() => $u->id])
            ->get('/no-such-page-' . uniqid())
            ->assertNotFound()
            ->assertSee('該網頁不存在')
            ->getContent();

        $this->assertStringContainsString('has-side-menu', $html, '頁首要是登入後的版面');
        $this->assertStringNotContainsString(route('login'), $html, '不該出現登入連結');
    }

    public function test_guest_gets_plain_404_on_unknown_url(): void
    {
        $html = $this->get('/no-such-page-' . uniqid())->assertNotFound()->assertSee('該網頁不存在')->getContent();

        $this->assertStringNotContainsString('has-side-menu', $html);
    }

    public function test_fallback_route_exists_and_uses_web_middleware(): void
    {
        $fallback = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(fn ($r) => $r->isFallback);

        $this->assertNotNull($fallback, 'routes/web.php 最後要有 Route::fallback');
        $this->assertContains('web', $fallback->gatherMiddleware(), 'fallback 要走 web 中介層才拿得到登入狀態');
    }

    // 沒帶 session cookie 的 404：不往下跑 session（掃描器亂打網址不會讓 sessions 表一直長；小布 2026-12-02 審查）
    public function test_unknown_url_without_session_cookie_stops_before_session(): void
    {
        $group = app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['web'];
        $this->assertSame(\App\Http\Middleware\SkipSessionForUnknownRoutes::class, $group[0], '要排在 web 群組最前面（StartSession 之前）');

        $hit = false;
        $mw = new \App\Http\Middleware\SkipSessionForUnknownRoutes();
        $fallback = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(fn ($r) => $r->isFallback);
        $req = \Illuminate\Http\Request::create('/wp-login.php');
        $req->setRouteResolver(fn () => $fallback);
        try {
            $mw->handle($req, function () use (&$hit) { $hit = true; return response('x'); });
            $this->fail('沒帶 cookie 應該直接 404');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            $this->assertFalse($hit, '沒有往下跑（不會開 session）');
        }

        // 帶著 session cookie：往下跑
        $req2 = \Illuminate\Http\Request::create('/wp-login.php', 'GET', [], [config('session.cookie') => 'abc']);
        $req2->setRouteResolver(fn () => $fallback);
        $mw->handle($req2, function () use (&$hit) { $hit = true; return response('x'); });
        $this->assertTrue($hit);

        // 真的頁面（不是 fallback）沒帶 cookie：照常往下跑
        $hit = false;
        $req3 = \Illuminate\Http\Request::create('/login');
        $req3->setRouteResolver(fn () => \Illuminate\Support\Facades\Route::getRoutes()->getByName('login'));
        $mw->handle($req3, function () use (&$hit) { $hit = true; return response('x'); });
        $this->assertTrue($hit);
    }

    // 不是 GET 的也一樣回 404，不會變成別的錯
    public function test_post_to_unknown_url_is_404(): void
    {
        $this->post('/no-such-page-' . uniqid(), [])->assertNotFound();
    }
}
