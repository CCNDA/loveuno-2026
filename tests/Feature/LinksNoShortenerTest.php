<?php

namespace Tests\Feature;

use Tests\TestCase;

// 頁尾社群、協會網站連結都用正式網址，不用短網址（熊叔叔 2026-11-30 TG「這個連結縮址，直接改成用正式網址即可」）
class LinksNoShortenerTest extends TestCase
{
    public function test_footer_links_are_not_shortened(): void
    {
        $shorteners = ['go.nien.co', 'go.hearty.me', 'bit.ly', 'reurl.cc', 'tinyurl.com', 'goo.gl'];
        foreach (config('loveuno.links') as $key => $url) {
            $host = parse_url($url, PHP_URL_HOST);
            $this->assertNotContains($host, $shorteners, "{$key} 還是短網址：{$url}");
            $this->assertStringStartsWith('https://', $url, "{$key} 要用 https");
        }
    }
}
