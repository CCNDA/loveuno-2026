<?php

namespace Tests\Feature;

use Tests\TestCase;

// 廣告位換成真的廣告圖（熊叔叔 2026-12-01 TG，Asana 1221042962143694）
class AdSlotTest extends TestCase
{
    private function render(): string
    {
        return view('partials.ad-slot')->render();
    }

    public function test_without_config_it_keeps_the_association_devote_box(): void
    {
        config(['loveuno.ad' => ['image' => '', 'link' => '', 'alt' => '']]);

        $html = $this->render();

        $this->assertStringContainsString('class="ad-box"', $html);
        $this->assertStringContainsString('支持愛諾園', $html);
        $this->assertStringNotContainsString('class="ad-img"', $html);
    }

    public function test_with_image_and_link_it_shows_the_ad_image(): void
    {
        config(['loveuno.ad' => ['image' => 'images/ads/demo-300x250.png', 'image_2x' => 'images/ads/demo-600x500.png', 'link' => 'https://example.org/event?a=1&b=2', 'alt' => '某某特會 <報名>']]);

        $html = $this->render();

        $this->assertStringContainsString('class="ad-img"', $html);
        $this->assertStringContainsString('href="https://example.org/event?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener sponsored"', $html);
        $this->assertStringContainsString('images/ads/demo-300x250.png', $html);
        $this->assertStringContainsString('images/ads/demo-600x500.png 2x', $html);
        $this->assertStringContainsString('alt="某某特會 &lt;報名&gt;"', $html);
        $this->assertStringContainsString('width="300" height="250"', $html);
        $this->assertStringNotContainsString('支持愛諾園', $html);
        $this->assertStringContainsString('<p class="ad-label">廣告</p>', $html);
    }

    public function test_link_must_be_https_otherwise_falls_back(): void
    {
        foreach (['javascript:alert(1)', 'http://example.org/', '//example.org/', ''] as $bad) {
            config(['loveuno.ad' => ['image' => 'images/ads/demo-300x250.png', 'link' => $bad, 'alt' => 'x']]);
            $html = $this->render();
            $this->assertStringContainsString('class="ad-box"', $html, "link={$bad}");
            $this->assertStringNotContainsString('class="ad-img"', $html, "link={$bad}");
        }
    }

    public function test_image_only_without_2x_has_no_srcset(): void
    {
        config(['loveuno.ad' => ['image' => 'images/ads/demo-300x250.png', 'link' => 'https://example.org/', 'alt' => 'x']]);

        $this->assertStringNotContainsString('srcset', $this->render());
    }
}
