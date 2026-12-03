<?php

namespace Tests\Feature;

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

// 系統信的純文字版（小霏 11/15 校對，Asana 1220544474030898）：
// 以前最下面那句「按鈕按不動…」後面會印成 Markdown「[網址](網址)」，同一個長網址連印兩遍，手機上一整塊。
// 純文字版本來就在按鈕那一行印了「按鈕名稱: 網址」，所以那句在純文字版拿掉；HTML 版（有真的按鈕）照舊保留。
class MailTextSubcopyTest extends TestCase
{
    private const URL = 'https://example.org/verify/abc?expires=123&signature=xyz';

    private function message(): MailMessage
    {
        return (new MailMessage)->subject('測試')->greeting('您好')->line('第一段')
            ->action('到身份認證', self::URL)->line('第二段')->salutation('愛諾園祝您平安、喜樂！');
    }

    public function test_plain_text_prints_the_url_once_and_no_markdown_link(): void
    {
        $text = (string) app(Markdown::class)->renderText('notifications::email', $this->message()->data());

        $this->assertStringNotContainsString('](', $text);
        $this->assertSame(1, substr_count($text, self::URL), $text);
        $this->assertStringContainsString('到身份認證: ' . self::URL, $text);
        $this->assertStringNotContainsString('按鈕按不動', $text);
        $this->assertStringNotContainsString("If you're having trouble", $text);
        $this->assertStringContainsString('愛諾園祝您平安、喜樂！', $text); // 署名還在
    }

    public function test_html_version_keeps_the_fallback_sentence_in_chinese(): void
    {
        $html = (string) app(Markdown::class)->render('notifications::email', $this->message()->data());

        $this->assertStringContainsString('按鈕按不動', $html);
        $this->assertStringNotContainsString("If you're having trouble", $html);
        $this->assertStringContainsString('example.org/verify/abc', $html);
    }

    public function test_plain_text_without_a_button_is_unchanged(): void
    {
        $m = (new MailMessage)->subject('測試')->greeting('您好')->line('只有一段')->salutation('愛諾園祝您平安、喜樂！');
        $text = (string) app(Markdown::class)->renderText('notifications::email', $m->data());

        $this->assertStringContainsString('只有一段', $text);
        $this->assertStringNotContainsString('](', $text);
    }
}
