<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 公測站整站 noindex（Asana 1221726758472964 第 1 項）
class SeoNoIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_off_by_default_no_header(): void
    {
        $this->get('/')->assertHeaderMissing('X-Robots-Tag');
        $this->get('/login')->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_on_every_kind_of_response_has_noindex(): void
    {
        config(['loveuno.seo_noindex' => true]);

        $this->get('/')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // 不存在的網址（SkipSessionForUnknownRoutes 會提早回 404）也要有
        $this->get('/no-such-page-'.uniqid())->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // 轉址也要有
        $this->get('/notes')->assertRedirect()->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
