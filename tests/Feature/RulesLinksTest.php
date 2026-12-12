<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 註冊頁與頁尾要看得到「會員規範」（小霏 11/15 檢測表：10 個公開頁只有 /terms 連到 /rules；Asana 1220543215782181）
class RulesLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_rules_page_opens(): void
    {
        $this->get('/rules')->assertOk()->assertSee('會員規範');
    }

    public function test_register_agreement_links_to_rules(): void
    {
        // 註冊頁預設關著；原本靠測試站 .env 開著才過（phpunit.xml 固定成預設值後要自己打開）
        config(['loveuno.registration_open' => true]);
        $html = $this->get('/register')->assertOk()->getContent();
        // 只看同意區塊那一段，免得被頁尾的連結矇過去
        $this->assertSame(1, preg_match('/<div class="auth-agree">(.*?)<\/div>/s', $html, $m), '找不到同意區塊');
        $agree = $m[1];
        $this->assertStringContainsString('href="' . route('rules') . '"', $agree);
        $this->assertStringContainsString('「會員規範」', $agree);
        // 原本兩個連結還在
        $this->assertStringContainsString('href="' . route('terms') . '"', $agree);
        $this->assertStringContainsString('href="' . route('privacy') . '"', $agree);
        // 三個都另開分頁，而且有給螢幕報讀的提示
        $this->assertSame(3, substr_count($agree, 'target="_blank"'));
        $this->assertSame(3, substr_count($agree, '（另開新分頁）'));
    }

    public function test_footer_has_rules_link_on_public_pages(): void
    {
        // 登入頁、註冊頁用的是沒有頁尾的版型（註冊頁靠同意區塊的連結，上一個測試在驗；登入頁只有隱私權政策一個連結，這次沒有動它）
        foreach (['/', '/about', '/faq', '/contact', '/terms', '/privacy', '/news', '/love-stories', '/rules'] as $path) {
            $html = $this->get($path)->getContent();
            $this->assertSame(1, preg_match('/<footer\b.*?<\/footer>/s', $html, $m), "{$path} 找不到頁尾");
            $this->assertStringContainsString('href="' . route('rules') . '"', $m[0], "{$path} 的頁尾沒有會員規範連結");
            $this->assertStringContainsString('>會員規範<', $m[0], "{$path} 的頁尾沒有「會員規範」字樣");
        }
    }
}
