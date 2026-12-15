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
        // 側選單（12/15 會議、熊叔叔 TG 甲）：頭像、名字都到個人檔案；相機小圖示到換大頭照
        $html = $this->actingAs($u)->get(route('center.account'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="avatar-change-main" href="' . preg_quote(route('profile.edit'), '#') . '">#u', $html);
        $this->assertMatchesRegularExpression('#<a class="avatar-change-badge-link" href="' . preg_quote(route('photo.edit'), '#') . '">#u', $html);
        $this->assertStringContainsString('href="' . route('profile.edit') . '" id="side-menu-title"', $html);
        // 自己的檔案：大頭像可以點；別人的檔案：不行
        $mine = $this->actingAs($u)->get(route('members.show', $u))->getContent();
        preg_match('#<div class="profile-avatar">.*?</div>#su', $mine, $m);
        $this->assertStringContainsString(route('photo.edit'), $m[0] ?? '');
        $theirs = $this->actingAs($u)->get(route('members.show', $other))->getContent();
        preg_match('#<div class="profile-avatar">.*?</div>#su', $theirs, $m2);
        $this->assertStringNotContainsString(route('photo.edit'), $m2[0] ?? 'x' . route('photo.edit'));
    }

    public function test_center_tabs_put_account_last(): void
    {
        $u = $this->member();
        $html = $this->actingAs($u)->get(route('center.account'))->assertOk()->getContent();
        preg_match('#<nav class="center-tabs".*?</nav>#su', $html, $m);
        $nav = $m[0] ?? '';
        $pos = fn (string $t) => mb_strpos($nav, $t);
        $this->assertNotFalse($pos('個人檔案'));
        $this->assertTrue($pos('個人檔案') < $pos('愛積點') && $pos('愛積點') < $pos('交友條件') && $pos('交友條件') < $pos('帳號管理'));
    }

    public function test_member_tabs_jump_to_tab_bar(): void
    {
        $u = $this->member();
        $other = $this->member();
        $html = $this->actingAs($u)->get(route('members.show', $other))->assertOk()->getContent();
        $this->assertStringContainsString('id="member-tabs"', $html);
        $this->assertStringContainsString(e(route('members.show', ['user' => $other, 'tab' => 'album'])) . '#member-tabs', $html);
        $this->assertStringContainsString(e(route('members.show', ['user' => $other, 'tab' => 'diary'])) . '#member-tabs', $html);
        $this->assertStringContainsString(route('members.show', $other) . '#member-tabs', $html);
        $this->assertStringContainsString(e(route('members.show', ['user' => $other, 'tab' => 'intro'])) . '#member-intro', $html);
    }

    public function test_wall_kind_filter_has_no_all_chip_and_toggles(): void
    {
        $u = $this->member();
        $nav = function (string $url) use ($u) {
            $html = $this->actingAs($u)->get($url)->assertOk()->getContent();
            preg_match('#<nav aria-label="心情日記牆：看哪一種">.*?</nav>#su', $html, $m);
            return $m[0] ?? '';
        };
        // 兩種都看：沒有「全部」那顆；兩顆都亮，點心情日記→只看代禱、點代禱→只看心情日記
        $all = $nav(route('home'));
        $this->assertStringNotContainsString('>全部<', $all);
        $this->assertSame(2, substr_count($all, 'chip-on'));
        $this->assertStringContainsString('href="' . e(route('home', ['kind' => 'prayer'])) . '" class="chip-on">心情日記', $all);
        $this->assertStringContainsString('href="' . e(route('home', ['kind' => 'diary'])) . '" class="chip-on">代禱事項', $all);
        // 只看心情日記：心情日記亮著、不能再取消；代禱暗的，點了回到兩種都看
        $diary = $nav(route('home', ['kind' => 'diary']));
        $this->assertMatchesRegularExpression('#<span class="chip-on" aria-current="page">心情日記#u', $diary);
        $this->assertStringContainsString('href="' . e(route('home')) . '">代禱事項', $diary);
    }

    public function test_home_side_ads_hidden_on_narrow_screens(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('#^\.home-side \.ad-slot \{ display: none; \}#m', $css);
        preg_match('#@media \(min-width: 64rem\) \{.*?\n\}#s', substr($css, strpos($css, '.home-grid { display: grid')  - 40), $m);
        $this->assertStringContainsString('.home-side .ad-slot { display: block; }', $m[0] ?? '');
    }
}
