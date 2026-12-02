<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 聯絡單送出後要有明確的「聯絡單已送出」（小秘 R-mira-1202-23；大沈紅隊複驗 Asana 1220479154828031：
// 「使用者送出後回到 /contact，畫面沒有『聯絡單已送出』的成功提示」）
class ContactSentTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $over = []): array
    {
        return array_merge(['name' => '測試者', 'email' => 'a@example.com', 'subject' => array_key_first(ContactMessage::SUBJECTS),
            'body' => '這是十個字以上的聯絡內容，請幫忙看看。'], $over);
    }

    public function test_after_sending_page_shows_sent_card_instead_of_empty_form(): void
    {
        $before = $this->get('/contact')->assertOk()->getContent();
        $this->assertStringContainsString('action="' . route('contact.store') . '"', $before);
        $this->assertStringNotContainsString('聯絡單已送出', $before);

        $this->post('/contact', $this->form())->assertSessionHasNoErrors()->assertRedirect(route('contact'));
        $this->assertSame(1, ContactMessage::count());

        $after = $this->get('/contact')->assertOk()->getContent();
        $this->assertStringContainsString('<span>聯絡單已送出</span>', $after);
        $this->assertMatchesRegularExpression('/<section class="sent-card" role="status"[^>]*tabindex="-1"[^>]*autofocus>/', $after);
        $this->assertStringNotContainsString('action="' . route('contact.store') . '"', $after, '送出成功那一次不再顯示空白表單');
        $this->assertStringContainsString('再寫一張聯絡單', $after);

        // 只顯示一次：再進來就是表單
        $again = $this->get('/contact')->assertOk()->getContent();
        $this->assertStringNotContainsString('聯絡單已送出', $again);
        $this->assertStringContainsString('action="' . route('contact.store') . '"', $again);
    }

    public function test_failed_validation_does_not_show_sent_card(): void
    {
        $this->post('/contact', $this->form(['body' => '短']))->assertSessionHasErrors('body');
        $this->assertSame(0, ContactMessage::count());
        $this->get('/contact')->assertOk()->assertDontSee('聯絡單已送出');
    }

    // 機器人（蜜罐欄有填）：畫面一樣說已送出，但沒有存
    public function test_honeypot_looks_sent_but_saves_nothing(): void
    {
        $this->post('/contact', $this->form(['website' => 'http://spam.example']))->assertRedirect(route('contact'));
        $this->assertSame(0, ContactMessage::count());
        $this->get('/contact')->assertOk()->assertSee('聯絡單已送出');
    }
}
