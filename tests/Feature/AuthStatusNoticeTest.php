<?php

namespace Tests\Feature;

use Tests\TestCase;

// 2026-12-21 熊叔叔 TG「版面怎麼長這樣？」：Email 驗證完回登入頁，「電子郵件驗證好了，請登入。」
// 被 layout 放在 main（左右兩欄格子）最上面，變成一大格綠塊、插圖被擠到右上。改成放進登入框裡。
class AuthStatusNoticeTest extends TestCase
{
    private function mainInner(string $html): string
    {
        $this->assertSame(1, preg_match('#<main[^>]*class="auth-page"[^>]*>(.*)</main>#s', $html, $m), 'main.auth-page 要在');

        return $m[1];
    }

    public function test_login_status_is_inside_auth_box_not_a_grid_cell(): void
    {
        $html = $this->withSession(['status' => '電子郵件驗證好了，請登入。'])->get(route('login'))->assertOk()->getContent();
        $main = $this->mainInner($html);

        // main 的第一個子元素要是插圖，不是提示（提示當格子的一格就是這個 bug）
        $this->assertMatchesRegularExpression('#^\s*(<!--.*?-->\s*)*<div class="auth-illustration"#s', $main);
        // 提示只出現一次，而且在登入框裡
        $this->assertSame(1, substr_count($html, '電子郵件驗證好了，請登入。'));
        $box = substr($main, strpos($main, 'class="auth-box"'));
        $this->assertStringContainsString('<p class="notice auth-notice" role="status">電子郵件驗證好了，請登入。</p>', $box);
    }

    public function test_register_status_is_inside_auth_box(): void
    {
        config(['loveuno.registration_open' => true]);
        $res = $this->withSession(['status' => '測試提示 R'])->get(route('register'));
        if ($res->status() === 404) {
            $this->markTestSkipped('註冊沒開');
        }
        $main = $this->mainInner($res->assertOk()->getContent());
        $this->assertMatchesRegularExpression('#^\s*(<!--.*?-->\s*)*<div class="auth-illustration"#s', $main);
        $this->assertSame(1, substr_count($main, '測試提示 R'));
        $this->assertStringContainsString('auth-notice', substr($main, strpos($main, 'class="auth-box"')));
    }

    public function test_other_pages_still_show_status_at_top_of_main(): void
    {
        $html = $this->withSession(['status' => '密碼重設信寄出了'])->get(route('password.request'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<p class="notice" role="status">密碼重設信寄出了</p>'));
    }
}
