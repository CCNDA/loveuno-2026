<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\Analytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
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
        // 廣告用途一律拒絕，而且要寫在 config 之前才有用
        $this->assertMatchesRegularExpression("/'consent', 'default', \{[^}]*ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' \}.*gtag\('config'/s", $html);
    }

    // 來源參數只送清單裡完全一樣的值：暱稱、編號、信箱、密碼連結放進來都不送
    public function test_campaign_values_outside_the_list_are_dropped(): void
    {
        foreach (['會員暱稱', '1234567', 'somebody@example.com', str_repeat('a1', 32), 'CCNDA 1234567', 'line@ccnda2', ''] as $bad) {
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'gbraid', 'wbraid', 'fbclid'] as $key) {
                $ga = $this->ga($this->get('/faq?' . http_build_query([$key => $bad]))->assertOk()->getContent());
                $this->assertSame('https://loveuno.com/faq', $ga['page_location'], "$key=$bad");
            }
        }
        $this->assertSame('https://loveuno.com/faq', $this->ga($this->get('/faq?utm_source[]=fb')->getContent())['page_location']);
        $ok = ['utm_source' => 'line@ccnda', 'utm_medium' => 'line', 'utm_campaign' => '官方@LINE服務項目'];
        $this->assertSame('https://loveuno.com/faq?' . http_build_query($ok), $this->ga($this->get('/faq?' . http_build_query($ok + ['utm_term' => 'x']))->getContent())['page_location']);
    }

    // 網址帶 {token}、{hash} 的路由，不管 GET、POST、有沒有列在清單，都不載入
    public function test_every_route_with_a_key_in_the_url_is_excluded(): void
    {
        $seen = [];
        foreach (Route::getRoutes() as $route) {
            if (array_intersect($route->parameterNames(), ['token', 'hash']) === []) {
                continue;
            }
            $request = Request::create('/x', $route->methods()[0]);
            $request->setRouteResolver(fn () => $route);
            $this->assertNull(Analytics::config($request), (string) $route->getName());
            $seen[] = $route->getName();
        }
        foreach (Analytics::SECRET_ROUTES as $name) {
            $this->assertContains($name, $seen);
        }
    }

    // 有編號的公開頁（見證、公告）也不送標題和編號：見證的標題可能有名字
    public function test_public_pages_with_a_number_send_template_only(): void
    {
        foreach (['love-stories.show' => '/love-stories/id', 'news.show' => '/news/id'] as $name => $path) {
            $route = Route::getRoutes()->getByName($name);
            $request = Request::create('/' . str_replace('/id', '/987', ltrim($path, '/')));
            $request->setRouteResolver(fn () => $route);
            $ga = Analytics::config($request);
            $this->assertSame('https://loveuno.com' . $path, $ga['page_location']);
            $this->assertSame($path, $ga['page_title']);
        }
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
