<?php

namespace Tests\Unit;

use App\Support\Linkify;
use PHPUnit\Framework\TestCase;

// 熊叔叔 12/12 TG「愛諾園日記可以自動加上超連結」「對了要開新視窗」
class LinkifyTest extends TestCase
{
    private const REL = 'target="_blank" rel="noopener noreferrer nofollow ugc"';

    public function test_url_in_diary_becomes_new_tab_link(): void
    {
        $out = Linkify::html("今天最想聽應該是這一首！\nhttps://youtu.be/LrQnnhAXLt0?si=FuPkYbpKJYwT01XX\n\n分享給大家");
        $this->assertStringContainsString('<a href="https://youtu.be/LrQnnhAXLt0?si=FuPkYbpKJYwT01XX" ' . self::REL . '>', $out);
        $this->assertStringContainsString('（開新分頁）', $out);
        $this->assertStringContainsString("\n\n分享給大家", $out);
    }

    public function test_html_is_escaped_and_only_our_anchor_is_markup(): void
    {
        $out = Linkify::html('<script>alert(1)</script> <a href="javascript:alert(1)">x</a> https://ok.example/');
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringNotContainsString('<a href="javascript', $out);
        $this->assertSame(1, substr_count($out, '<a '));
        $this->assertStringContainsString('<a href="https://ok.example/"', $out);
    }

    public function test_quote_cannot_break_out_of_href(): void
    {
        $out = Linkify::html('https://x.example/"onmouseover="alert(1)');
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*onmouseover/', $out);
        $this->assertStringContainsString('&quot;', $out);
    }

    public function test_javascript_and_other_schemes_are_not_linked(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,hi', 'ftp://x.example/', 'www.example.com'] as $s) {
            $this->assertStringNotContainsString('<a ', Linkify::html($s), $s);
        }
    }

    public function test_chinese_and_trailing_punctuation_stay_outside(): void
    {
        $out = Linkify::html('看這個https://a.example/p。好棒，(https://b.example/q), https://c.example/r.');
        $this->assertStringContainsString('<a href="https://a.example/p" ', $out);
        $this->assertStringContainsString('<a href="https://b.example/q" ', $out);
        $this->assertStringContainsString('<a href="https://c.example/r" ', $out);
        $this->assertStringContainsString('</a>。好棒', $out);
        $this->assertStringContainsString('</a>),', $out);
    }

    public function test_balanced_parentheses_kept(): void
    {
        $out = Linkify::html('https://zh.wikipedia.org/wiki/Foo_(bar)');
        $this->assertStringContainsString('<a href="https://zh.wikipedia.org/wiki/Foo_(bar)" ', $out);
    }

    public function test_ampersand_query_is_escaped_once(): void
    {
        $out = Linkify::html('https://x.example/?a=1&b=2');
        $this->assertStringContainsString('href="https://x.example/?a=1&amp;b=2"', $out);
    }

    public function test_plain_text_and_null(): void
    {
        $this->assertSame('沒有網址 &lt;b&gt;', Linkify::html('沒有網址 <b>'));
        $this->assertSame('', Linkify::html(null));
        $this->assertSame('http://。', Linkify::html('http://。'));
    }
}
