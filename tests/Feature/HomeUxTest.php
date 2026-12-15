<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 熊叔叔 2026-12-15 TG 四點（Asana 1221505911716397）
class HomeUxTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_hero_leads_with_register_and_login_not_devote(): void
    {
        config(['loveuno.registration_open' => true]);
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('#<section class="landing-hero".*?</section>#su', $html, $m);
        $hero = $m[0] ?? '';
        $this->assertStringContainsString('class="button" href="' . route('register') . '"', $hero);   // 主要按鈕＝註冊
        $this->assertStringContainsString('class="button button-light" href="' . route('login') . '"', $hero);
        $this->assertStringContainsString('class="pill-link" href="' . e(config('loveuno.links.devote')) . '"', $hero); // 奉獻是次要
        $this->assertStringNotContainsString('class="button" href="' . e(config('loveuno.links.devote')) . '"', $hero);
        $this->assertLessThan(strpos($hero, 'landing-hero-devote'), strpos($hero, 'landing-hero-actions'));     // 註冊登入排在奉獻前面
    }

    public function test_hero_when_registration_closed_shows_login_only(): void
    {
        config(['loveuno.registration_open' => false]);
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('#<section class="landing-hero".*?</section>#su', $html, $m);
        $this->assertStringContainsString('class="button" href="' . route('login') . '"', $m[0]);
        $this->assertStringNotContainsString(route('register'), $m[0]);
    }

    public function test_photo_upload_is_on_profile_edit_not_intro(): void
    {
        $u = $this->member();
        $this->actingAs($u)->get(route('profile.edit'))->assertOk()->assertSee('id="photo-section"', false)->assertSee(route('photo.update'), false);
        $this->actingAs($u)->get(route('profile.intro'))->assertOk()->assertDontSee('id="photo-section"', false);
    }

    public function test_clicking_own_avatar_goes_to_photo_edit(): void
    {
        $u = $this->member();
        $other = $this->member();
        // 側選單：頭像連到換大頭照、名字連到會員中心
        $html = $this->actingAs($u)->get(route('center.account'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="avatar-change" href="' . preg_quote(route('photo.edit'), '#') . '">#u', $html);
        $this->assertStringContainsString('href="' . route('center.account') . '" id="side-menu-title"', $html);
        // 自己的檔案：大頭像可以點；別人的檔案：不行
        $mine = $this->actingAs($u)->get(route('members.show', $u))->getContent();
        preg_match('#<div class="profile-avatar">.*?</div>#su', $mine, $m);
        $this->assertStringContainsString(route('photo.edit'), $m[0] ?? '');
        $theirs = $this->actingAs($u)->get(route('members.show', $other))->getContent();
        preg_match('#<div class="profile-avatar">.*?</div>#su', $theirs, $m2);
        $this->assertStringNotContainsString(route('photo.edit'), $m2[0] ?? 'x' . route('photo.edit'));
    }
}
