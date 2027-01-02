<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 2026-12-25 公開頁檢測 L2／L3（首頁、關於、常見問題、登入）
class PublicPageContentTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['/', '/about', '/faq', '/login'];

    public function test_home_does_not_claim_launch_year_2024(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('2024年最新推出', $html);
        $this->assertStringNotContainsString('2024 年最新推出', $html);
        $this->assertStringContainsString('全新改版上線', $html);
    }

    public function test_home_template_has_no_hardcoded_simplified_testimonial(): void
    {
        // 第 4 篇見證標題「James & Winnie 爱的见证」是資料庫的內容（舊站 testi 匯入），不在程式裡；
        // 這裡只擋「有人把它寫死進樣板」。資料庫那筆要另外改（見 patch 說明）。
        $this->assertStringNotContainsString('爱的见证', file_get_contents(resource_path('views/home.blade.php')));
        $this->assertStringNotContainsString('爱的见证', $this->get('/')->assertOk()->getContent());
    }

    public function test_about_has_no_unsourced_statistics(): void
    {
        // 熊叔叔 12/26 TG「abt 甲 整段拿掉數字改寫」：主計處數字、「愛X公寓」比例是舊站照搬、看不出年份出處
        $html = $this->get('/about')->assertOk()->getContent();
        foreach (['主計處', '愛X公寓', '50 萬', '每 100 位', '每 5 位', '每 21 位', '1,000 萬'] as $s) {
            $this->assertStringNotContainsString($s, $html, "關於頁不該再有「{$s}」");
        }
        $this->assertStringContainsString('台灣有很多單身的朋友', $html);
        $this->assertStringNotContainsString('逐年增加', $html);   // 沒有資料來源的說法不寫
    }

    public function test_images_and_icons_on_public_pages_exist_in_public(): void
    {
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        foreach (self::PAGES as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            preg_match_all('#<img\b[^>]*\bsrc="([^"]+)"#u', $html, $imgs);
            preg_match_all('#<link\b[^>]*\brel="(?:icon|apple-touch-icon)"[^>]*\bhref="([^"]+)"#u', $html, $icons);
            $srcs = array_merge($imgs[1], $icons[1]);
            $this->assertNotEmpty($srcs, "{$page} 沒有任何圖片？");
            foreach ($srcs as $src) {
                $src = html_entity_decode($src);
                $host = parse_url($src, PHP_URL_HOST);
                if ($host !== null && $host !== $appHost) {
                    continue; // 會員照片、見證照片在外部圖床，不在 public/
                }
                $path = (string) parse_url($src, PHP_URL_PATH);
                $file = public_path(ltrim($path, '/'));
                $this->assertFileExists($file, "{$page} 的 {$src} 找不到檔案");
                $this->assertGreaterThan(0, filesize($file), "{$page} 的 {$src} 是空檔");
            }
        }
    }

    public function test_favicon_ico_is_not_empty(): void
    {
        // 瀏覽器、檢測工具會直接要 /favicon.ico；Laravel 骨架附的是 0 位元組的空檔，會被當成壞圖
        $ico = file_get_contents(public_path('favicon.ico'));
        $this->assertGreaterThan(22, strlen($ico));
        $this->assertSame("\x00\x00\x01\x00", substr($ico, 0, 4)); // ICO 檔頭
        // 第一張圖照目錄取出來真的解一次，檔頭對、內容壞掉也抓得到
        $dir = unpack('Cw/Ch/Ccolors/Cres/vplanes/vbits/Vsize/Voffset', substr($ico, 6, 16));
        $png = substr($ico, $dir['offset'], $dir['size']);
        $this->assertSame($dir['size'], strlen($png), 'favicon.ico 被截斷');
        $img = @imagecreatefromstring($png);
        $this->assertNotFalse($img, 'favicon.ico 裡的圖解不開');
        $this->assertSame([$dir['w'], $dir['h']], [imagesx($img), imagesy($img)]);
    }
}
