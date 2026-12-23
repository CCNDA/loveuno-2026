<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\LoveStory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Asana 1221726758472964 第 3、5 項：各頁標題描述、OG、JSON-LD、llms.txt（文案集中在 config/seo.php）
class SeoMetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://beta.example.test']);
    }

    private function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return array_map(fn ($j) => json_decode($j, true, 512, JSON_THROW_ON_ERROR), $m[1]);
    }

    public function test_home_has_title_description_og_and_website_jsonld(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<title>基督徒單身交友｜愛諾園</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="'.e(config('seo.pages.home.description')).'">', $html);
        $this->assertStringContainsString('<meta property="og:url" content="https://beta.example.test/">', $html);
        $this->assertStringContainsString('<meta property="og:title" content="基督徒單身交友｜愛諾園">', $html);
        $ld = $this->jsonLd($html);
        $this->assertCount(1, $ld);
        $types = array_column($ld[0]['@graph'], '@type');
        $this->assertSame(['WebSite', 'Organization'], $types);
        $this->assertSame('https://beta.example.test/', $ld[0]['@graph'][0]['url']);
        $this->assertSame('中華基督教網路發展協會', $ld[0]['@graph'][1]['name']);
    }

    public function test_each_public_page_uses_config_description_and_keeps_its_own_title(): void
    {
        foreach (['/about' => 'about', '/faq' => 'faq', '/rules' => 'rules', '/contact' => 'contact', '/terms' => 'terms', '/privacy' => 'privacy', '/love-stories' => 'love-stories.index', '/news' => 'news.index'] as $url => $name) {
            $html = $this->get($url)->assertOk()->getContent();
            $desc = e(config('seo.pages')[$name]['description']);
            $this->assertStringContainsString('<meta name="description" content="'.$desc.'">', $html, $url);
            $this->assertStringContainsString('<meta property="og:description" content="'.$desc.'">', $html, $url);
            $this->assertSame(1, substr_count($html, 'property="og:title"'), $url);
        }
        $this->get('/about')->assertSee('<title>關於愛諾園｜愛諾園</title>', false);
        $this->get('/rules')->assertSee('<title>會員規範｜愛諾園</title>', false);
    }

    public function test_copy_is_changed_in_config_only(): void
    {
        config(['seo.pages.about.description' => '定稿後的新說明 <b>"引號"</b>']);
        $this->get('/about')->assertSee('<meta name="description" content="定稿後的新說明 &lt;b&gt;&quot;引號&quot;&lt;/b&gt;">', false);
        config(['seo.og_image' => 'https://cdn.example.test/og.png']);
        $this->get('/faq')->assertSee('<meta property="og:image" content="https://cdn.example.test/og.png">', false);
    }

    public function test_faq_jsonld_matches_page_questions(): void
    {
        $html = $this->get('/faq')->assertOk()->getContent();
        $ld = $this->jsonLd($html);
        $this->assertCount(1, $ld);
        $this->assertSame('FAQPage', $ld[0]['@type']);
        $qs = array_column($ld[0]['mainEntity'], 'name');
        $this->assertContains('加入愛諾園需要什麼條件？', $qs);
        foreach ($qs as $q) {
            $this->assertStringContainsString(e($q), $html);
        }
        $this->assertGreaterThan(10, count($qs));
    }

    public function test_love_story_article_jsonld_without_member_names_and_escapes_title(): void
    {
        $a = User::factory()->create(['name' => '甲弟兄暱稱']);
        $s = LoveStory::forceCreate(['submitter_id' => $a->id, 'title' => '我們的</script><b>見證', 'body' => str_repeat('感謝主', 60), 'status' => 'approved', 'approved_at' => now()]);
        $html = $this->get('/love-stories/'.$s->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('</script><b>', $html);
        $ld = $this->jsonLd($html);
        $this->assertCount(1, $ld);
        $this->assertSame('Article', $ld[0]['@type']);
        $this->assertSame('我們的</script><b>見證', $ld[0]['headline']);
        $this->assertSame('中華基督教網路發展協會', $ld[0]['author']['name']);
        $this->assertStringNotContainsString('甲弟兄暱稱', json_encode($ld, JSON_UNESCAPED_UNICODE));
        // 見證單篇只有自己那組 OG（article），版面不再加一組
        $this->assertSame(1, substr_count($html, 'property="og:title"'));
        $this->assertStringContainsString('<meta property="og:type" content="article">', $html);
    }

    public function test_news_show_description_is_body_excerpt(): void
    {
        $n = Announcement::forceCreate(['title' => '公告甲', 'body' => "第一行\n\n".str_repeat('好', 200), 'published_at' => now()->subDay()]);
        $html = $this->get('/news/'.$n->id)->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="description" content="第一行 '.str_repeat('好', 116).'…">', $html);
        $this->assertStringContainsString('<title>公告甲｜站務公告｜愛諾園</title>', $html);
        $this->assertStringContainsString('<meta property="og:url" content="https://beta.example.test/news/'.$n->id.'">', $html);
    }

    public function test_non_public_and_error_pages_have_no_og_or_jsonld(): void
    {
        foreach (['/login', '/forgot-password', '/feedback'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('og:title', $html, $url);
            $this->assertStringNotContainsString('application/ld+json', $html, $url);
            $this->assertStringContainsString('<meta name="description" content="'.e(config('seo.default_description')).'">', $html, $url);
        }
        $this->get('/news/999999')->assertNotFound()->assertDontSee('og:title', false);
        // 登入後的首頁是動態牆，不放首頁 JSON-LD
        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertDontSee('application/ld+json', false);
    }

    public function test_og_and_jsonld_urls_use_app_url_not_request_host(): void
    {
        config(['app.url' => 'https://www.example.test']);
        $a = User::factory()->create();
        $s = LoveStory::forceCreate(['submitter_id' => $a->id, 'title' => '見證', 'body' => str_repeat('感謝主', 60), 'status' => 'approved', 'approved_at' => now()]);
        $html = $this->get('http://other-host.test/love-stories/'.$s->id)->assertOk()->getContent();
        $this->assertStringContainsString('<meta property="og:url" content="https://www.example.test/love-stories/'.$s->id.'">', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://www.example.test/images/app/icon-512.png">', $html);
        $ld = $this->jsonLd($html)[0];
        $this->assertSame('https://www.example.test/love-stories/'.$s->id, $ld['url']);
        $this->assertSame('https://www.example.test/images/app/icon-512.png', $ld['publisher']['logo']);
        // 頁面內的連結、CSS 跟 request 主機走沒關係；只看對外的 SEO 標記（canonical、og:*、JSON-LD）
        $home = $this->get('http://other-host.test/')->assertOk()->getContent();
        foreach ([$home, $html] as $page) {
            preg_match_all('#<link rel="canonical"[^>]*>|<meta property="og:[^>]*>|<script type="application/ld\+json">.*?</script>#s', $page, $m);
            $this->assertNotEmpty($m[0]);
            $this->assertStringNotContainsString('other-host.test', implode("\n", $m[0]));
        }
    }

    public function test_invalid_utf8_in_jsonld_is_substituted_not_thrown(): void
    {
        // 資料庫 utf8mb4 存不進壞字，直接測產生器：舊資料搬進來的標題若有壞 UTF-8，換成 U+FFFD、不丟例外
        $this->assertStringContainsString("\u{FFFD}", json_decode(substr(\App\Support\Seo::jsonLd(['headline' => "壞\xC3("]), 35, -9), true)['headline']);
    }

    public function test_llms_txt_skips_page_without_config_name(): void
    {
        $pages = config('seo.pages');
        unset($pages['faq']['name']);
        config(['seo.pages' => $pages, 'seo.llms.pages' => ['about', 'faq', 'no-such-page']]);
        $txt = $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString('/about)', $txt);
        $this->assertStringNotContainsString('/faq)', $txt);
    }

    public function test_news_excerpt_does_not_split_emoji_sequence(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $n = Announcement::forceCreate(['title' => '公告', 'body' => str_repeat('好', 119).$family.'尾巴', 'published_at' => now()->subDay()]);
        $this->get('/news/'.$n->id)->assertOk()->assertSee('<meta name="description" content="'.str_repeat('好', 119).$family.'…">', false);
    }

    public function test_llms_txt_lists_public_pages_on_this_site(): void
    {
        $res = $this->get('/llms.txt')->assertOk();
        $this->assertStringStartsWith('text/plain', $res->headers->get('Content-Type'));
        $txt = $res->getContent();
        $this->assertStringStartsWith("# 愛諾園（LoveUno）\n\n> ", $txt);
        foreach (['/about', '/faq', '/rules', '/love-stories', '/news'] as $p) {
            $this->assertStringContainsString('](https://beta.example.test'.$p.')：', $txt, $p);
        }
        $this->assertStringContainsString("## 不公開\n", $txt);
        $this->assertStringNotContainsString('/login', $txt);
        $this->assertFileDoesNotExist(public_path('llms.txt'), '靜態檔會被 nginx 先送出');
    }
}
