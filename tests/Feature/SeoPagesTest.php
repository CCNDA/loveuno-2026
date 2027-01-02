<?php

namespace Tests\Feature;

use App\Http\Controllers\FeedbackController;
use App\Models\Announcement;
use App\Models\LoveStory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 小秘 12/21 SEO 檢查（Asana 1221726758472964 第 2、4 項）：登入類頁 noindex、canonical、sitemap.xml、robots.txt、回饋頁 from 不再無限套
class SeoPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://beta.example.test']);
    }

    public function test_auth_and_feedback_pages_noindex_even_when_site_switch_off(): void
    {
        $this->get('/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/forgot-password')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/feedback')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // 公開頁照常可收錄
        $this->get('/about')->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $this->get('/')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_canonical_only_on_public_pages_and_uses_app_url(): void
    {
        $this->get('/about')->assertSee('<link rel="canonical" href="https://beta.example.test/about">', false);
        $this->get('/')->assertSee('<link rel="canonical" href="https://beta.example.test/">', false);
        $this->get('/faq?utm_source=x')->assertSee('<link rel="canonical" href="https://beta.example.test/faq">', false);
        $this->get('/news?page=2')->assertSee('<link rel="canonical" href="https://beta.example.test/news?page=2">', false);
        $this->get('/news?page=1')->assertSee('<link rel="canonical" href="https://beta.example.test/news">', false);
        $this->get('/login')->assertDontSee('rel="canonical"', false);
        $this->get('/feedback')->assertDontSee('rel="canonical"', false);
        // 只有列表頁保留 page；其他公開頁的 ?page= 要去掉（小雙 12/22 審反例 3）
        $this->get('/about?page=999')->assertSee('<link rel="canonical" href="https://beta.example.test/about">', false);
        $this->get('/love-stories?page=3')->assertSee('<link rel="canonical" href="https://beta.example.test/love-stories?page=3">', false);
        // 公開路由但內容不存在 → 404 錯誤頁不能有 canonical（小雙 12/22 審反例 2）
        $this->get('/news/999999')->assertNotFound()->assertDontSee('rel="canonical"', false);
        $this->get('/love-stories/999999')->assertNotFound()->assertDontSee('rel="canonical"', false);
    }

    public function test_sitemap_lists_only_public_published_pages(): void
    {
        $author = User::factory()->create();
        $ok = LoveStory::forceCreate(['submitter_id' => $author->id, 'title' => '見證甲', 'body' => str_repeat('感謝主', 20), 'status' => 'approved', 'approved_at' => now()]);
        $pending = LoveStory::forceCreate(['submitter_id' => $author->id, 'title' => '見證乙', 'body' => str_repeat('感謝主', 20), 'status' => 'pending']);
        $pub = Announcement::forceCreate(['title' => '公告甲', 'body' => '內容', 'published_at' => now()->subDay()]);
        $draft = Announcement::forceCreate(['title' => '公告乙', 'body' => '內容', 'published_at' => null]);
        $future = Announcement::forceCreate(['title' => '公告丙', 'body' => '內容', 'published_at' => now()->addDay()]);

        $res = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', $res->headers->get('Content-Type'));
        $xml = $res->getContent();
        $this->assertNotFalse(simplexml_load_string($xml), '要是合法 XML');
        foreach (['/', '/about', '/faq', '/love-stories', '/news', '/love-stories/'.$ok->id, '/news/'.$pub->id] as $p) {
            $this->assertStringContainsString('<loc>https://beta.example.test'.$p.'</loc>', $xml, $p);
        }
        foreach (['/love-stories/'.$pending->id.'<', '/news/'.$draft->id.'<', '/news/'.$future->id.'<', '/login', '/feedback', '/register'] as $p) {
            $this->assertStringNotContainsString($p, $xml, $p);
        }
    }

    public function test_robots_txt_points_to_sitemap_on_this_site(): void
    {
        $res = $this->get('/robots.txt')->assertOk();
        $this->assertStringStartsWith('text/plain', $res->headers->get('Content-Type'));
        $this->assertStringContainsString("User-agent: *\nDisallow:\n", $res->getContent());
        $this->assertStringContainsString('Sitemap: https://beta.example.test/sitemap.xml', $res->getContent());
        $this->assertFileDoesNotExist(public_path('robots.txt'), '靜態 robots.txt 會被 nginx 先送出，路由就不會跑');
    }

    public function test_feedback_from_unwraps_nested_feedback_urls(): void
    {
        $this->assertSame('/about', FeedbackController::safePage('/about'));
        $this->assertSame('/about', FeedbackController::safePage('/feedback?from=%2Fabout'));
        $this->assertSame('/about', FeedbackController::safePage('/feedback?from='.urlencode('/feedback?from='.urlencode('/about'))));
        $this->assertSame('', FeedbackController::safePage('/feedback'));
        // 大小寫不同也要拆（小雙 12/22 審反例 1a）
        $this->assertSame('/about', FeedbackController::safePage('/Feedback?from=%2Fabout'));
        $this->assertSame('/about', FeedbackController::safePage('/FEEDBACK/?from=%2Fabout'));
        $this->assertSame('', FeedbackController::safePage('/feedback?from=https%3A%2F%2Fevil.test'));
        // 套太多層就放棄，不會遞迴到底
        $deep = '/about';
        for ($i = 0; $i < 8; $i++) {
            $deep = '/feedback?from='.urlencode($deep);
        }
        $this->assertSame('', FeedbackController::safePage($deep));
    }

    // ?from[]=a 陣列：回饋頁照常 200，不能 500（小雙 12/22 審反例 1b）
    public function test_feedback_page_with_array_from_is_ok(): void
    {
        $this->get('/feedback?from[]=a')->assertOk();
        $this->get('/feedback?from[x]=%2Fabout')->assertOk();
    }

    public function test_beta_banner_feedback_link_on_feedback_page_keeps_original_from(): void
    {
        config(['loveuno.seo_noindex' => true]); // 橫幅只在公測站（SEO_NOINDEX）顯示
        $html = $this->get('/feedback?from='.urlencode('/about'))->assertOk()->getContent();
        $this->assertStringNotContainsString('from=%2Ffeedback', $html, '回饋頁上的回報連結不能再把 /feedback 自己帶進去');
        $this->assertStringContainsString('feedback?from=%2Fabout', $html);
        // 已經被套過的舊網址進來：連結要拆回最裡面那頁（12/22 起站實打發現原樣帶回巢狀 from）
        $nested = '/feedback?from='.urlencode('/feedback?from='.urlencode('/about'));
        $html = $this->get($nested)->assertOk()->getContent();
        $this->assertStringNotContainsString('from=%2Ffeedback', $html);
        $this->assertStringContainsString('feedback?from=%2Fabout', $html);
    }
}
