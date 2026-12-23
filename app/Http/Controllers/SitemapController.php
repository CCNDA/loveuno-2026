<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\LoveStory;
use App\Support\Seo;
use Illuminate\Http\Response;

// sitemap.xml 與 robots.txt（小秘 12/21 SEO 檢查；Asana 1221726758472964 第 4 項）
// - sitemap 只列公開頁：首頁、關於、FAQ、聯絡、站規、條款、隱私、愛情故事（已核准）、最新消息（已發布）
// - robots.txt 改成程式產生（原本是 public/robots.txt 靜態檔），Sitemap 那行才能照各站 APP_URL 指對網域
// - 公測站整站 noindex 靠 X-Robots-Tag（SEO_NOINDEX），robots.txt 不寫 Disallow：Disallow 了搜尋引擎就看不到 noindex
class SitemapController extends Controller
{
    private const STATIC_ROUTES = ['home', 'about', 'faq', 'contact', 'rules', 'terms', 'privacy', 'love-stories.index', 'news.index'];

    public function sitemap(): Response
    {
        $base = Seo::base();
        $urls = [];
        foreach (self::STATIC_ROUTES as $name) {
            $path = route($name, [], false);
            $urls[] = ['loc' => $base.($path === '' ? '/' : $path), 'lastmod' => null];
        }
        foreach (LoveStory::published()->get(['id', 'approved_at', 'updated_at']) as $s) {
            $urls[] = ['loc' => $base.route('love-stories.show', $s, false), 'lastmod' => $s->updated_at ?? $s->approved_at];
        }
        foreach (Announcement::published()->orderByDesc('published_at')->get(['id', 'published_at', 'updated_at']) as $a) {
            $urls[] = ['loc' => $base.route('news.show', $a, false), 'lastmod' => $a->updated_at ?? $a->published_at];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $u) {
            $xml .= '  <url><loc>'.htmlspecialchars($u['loc'], ENT_XML1).'</loc>'
                .($u['lastmod'] ? '<lastmod>'.$u['lastmod']->toAtomString().'</lastmod>' : '')
                .'</url>'."\n";
        }
        $xml .= '</urlset>'."\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    // llms.txt（https://llmstxt.org）：站名、一句話介紹、公開頁連結與說明、哪些不公開；文案在 config/seo.php
    public function llms(): Response
    {
        $c = config('seo.llms');
        $txt = '# '.$c['title']."\n\n> ".$c['summary']."\n\n## 公開頁面\n\n";
        foreach ($c['pages'] as $name) {
            $page = config('seo.pages')[$name] ?? null; // 路由名稱有「.」，不能用 config 的點號路徑
            if (empty($page['name'])) {
                continue; // 文案少了名字就不列，不讓整支 500（小布 12/24 審）
            }
            $txt .= '- ['.$page['name'].']('.Seo::base().route($name, [], false).')：'.($page['description'] ?? '')."\n";
        }
        $txt .= "\n## 不公開\n\n".$c['private']."\n";

        return response($txt, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function robots(): Response
    {
        $txt = "User-agent: *\nDisallow:\n\nSitemap: ".Seo::base()."/sitemap.xml\n";

        return response($txt, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
