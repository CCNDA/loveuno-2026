<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Google Analytics（熊叔叔 2027-01-01）：正式站才有、後台沒有、會員編號和密碼連結不送出去
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'G-7X61WCE0KM';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://loveuno.com', 'services.ga4.id' => self::ID, 'loveuno.seo_noindex' => false]);
        $this->app['env'] = 'production';
    }

    private function member(array $over = []): User
    {
        $u = User::factory()->create(['name' => '暱稱不能外流'] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    private function ga(string $html): ?array
    {
        return preg_match('/\}\)\((\{.*?\})\);/s', $html, $m) ? json_decode($m[1], true) : null;
    }

    public function test_public_page_has_tag_with_campaign_source_only(): void
    {
        $html = $this->get('/faq?utm_source=fb&q=secret&page=2')->assertOk()->assertSee('gtag/js?id=' . self::ID, false)->getContent();
        $this->assertSame(['id' => self::ID, 'page_location' => 'https://loveuno.com/faq?utm_source=fb', 'page_title' => null], $this->ga($html));
        $this->assertSame('https://loveuno.com/', $this->ga($this->get('/')->getContent())['page_location']);
    }

    public function test_member_pages_send_no_id_or_name(): void
    {
        $me = $this->member();
        $other = $this->member();
        $ga = $this->ga($this->actingAs($me)->get("/members/{$other->id}?from=abc")->assertOk()->getContent());
        $this->assertSame('https://loveuno.com/members/id', $ga['page_location']);
        $this->assertSame('/members/id', $ga['page_title']);
    }

    public function test_secret_links_admin_and_error_pages_have_no_tag(): void
    {
        $this->get('/reset-password/abcdef?email=a@example.com')->assertOk()->assertDontSee('googletagmanager');
        $this->get('/no-such-page')->assertNotFound()->assertDontSee('googletagmanager');
        $this->actingAs($this->member(['is_admin' => true]))->get('/admin/members')->assertOk()->assertDontSee('googletagmanager');
    }

    public function test_only_on_production(): void
    {
        config(['loveuno.seo_noindex' => true]);
        $this->get('/faq')->assertDontSee('googletagmanager');
        config(['loveuno.seo_noindex' => false, 'services.ga4.id' => '']);
        $this->get('/faq')->assertDontSee('googletagmanager');
        config(['services.ga4.id' => self::ID]);
        $this->app['env'] = 'testing';
        $this->get('/faq')->assertDontSee('googletagmanager');
    }
}
