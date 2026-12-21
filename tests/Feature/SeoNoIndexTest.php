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
        $this->get('/about')->assertHeaderMissing('X-Robots-Tag');  // /login 不管開關都 noindex（Seo::NOINDEX_ROUTES）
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

    // 維護模式 503 是排在 NoIndex 前面的全域中介層提早回的；NoIndex 要 prepend 在最外層才帶得到（小雙、小布 12/22 審）
    public function test_on_maintenance_mode_503_also_has_noindex(): void
    {
        config(['loveuno.seo_noindex' => true]);
        $this->app->maintenanceMode()->activate(['time' => time(), 'retry' => null, 'refresh' => null, 'secret' => null, 'status' => 503, 'template' => null]);
        try {
            $this->get('/')->assertStatus(503)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
    }
}
