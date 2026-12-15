<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 2026-12-15 熊叔叔 TG：會員好幾次登入後畫面變成自己發過的照片
class LoginIntendedTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $u = User::factory()->create(['password' => 'secret-pass-1']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function loginAfterVisiting(string $url): \Illuminate\Testing\TestResponse
    {
        $u = $this->member();
        $this->get($url)->assertRedirect(route('login'));   // 沒登入時被擋，記下「本來要去的網址」
        $this->assertSame($url, session('url.intended'));

        return $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1']);
    }

    public function test_image_urls_are_not_followed_after_login(): void
    {
        foreach (['/diaries/5/image', '/photos/3', '/album/7?s=t', '/admin/reports/2/screenshot'] as $path) {
            $this->loginAfterVisiting(url($path))->assertRedirect(route('home'));
            auth()->logout();
            $this->flushSession();
        }
    }

    public function test_normal_page_is_still_followed(): void
    {
        $this->loginAfterVisiting(route('notes.index'))->assertRedirect(route('notes.index'));
    }

    public function test_unknown_url_falls_back_to_home(): void
    {
        $u = $this->member();
        $this->withSession(['url.intended' => 'https://evil.example/notes'])
            ->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1'])
            ->assertRedirect(route('home'));
    }

    public function test_image_requests_by_fetch_dest_are_not_remembered(): void
    {
        // 第一道（小布 12/15 建議）：<img> 送 Sec-Fetch-Dest: image，被擋時不記；以後新增的圖片路由不用記得加名單
        $this->get(route('notes.index'), ['Sec-Fetch-Dest' => 'image'])->assertRedirect(route('login'));
        $this->assertNull(session('url.intended'));
        // 整頁瀏覽（document）照舊記
        $this->get(route('notes.index'), ['Sec-Fetch-Dest' => 'document'])->assertRedirect(route('login'));
        $this->assertSame(route('notes.index'), session('url.intended'));
    }
}
