<?php

namespace Tests\Feature;

use App\Http\Controllers\SettingsController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 公測橫幅（熊叔叔 11/23 TG 選甲）：全站匯入後是真資料，不能再說「展示版、示範資料」
class BetaBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_banner_says_beta_and_links_feedback(): void
    {
        config(['loveuno.seo_noindex' => true]); // 公測站
        $this->get('/login')->assertOk()
            ->assertSee('公測站')->assertSee('資料跟舊站同步')
            ->assertDontSee('示範資料')
            ->assertSee(route('feedback.create', ['from' => '/login']), false);
    }

    // 正式站不能說自己是公測站（2027/1/1 切換預演發現橫幅寫死）
    public function test_production_pages_do_not_say_beta(): void
    {
        config(['loveuno.seo_noindex' => false]);
        foreach (['/', '/login', '/faq'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('資料跟舊站同步')->assertDontSee('demo-banner');
        }
    }

    public function test_delete_disabled_message_does_not_say_beta(): void
    {
        $this->assertStringNotContainsString('公測', SettingsController::DELETE_DISABLED);
    }
}
