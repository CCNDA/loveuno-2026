<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 廣告位接 Google Ad Manager、動態牆右欄放兩個 300x250（熊叔叔 2026-12-01 TG，Asana 1221042962143694）
class AdSlotTest extends TestCase
{
    use RefreshDatabase;

    private function slot(?string $unit = null): string
    {
        return view('partials.ad-slot', $unit === null ? [] : ['unit' => $unit])->render();
    }

    private function gam(bool $on): void
    {
        config(['loveuno.gam' => ['enabled' => $on, 'network' => '1002710', 'units' => ['LoveunoA', 'LoveunoB']]]);
    }

    public function test_gam_off_first_slot_keeps_devote_box_and_second_slot_is_empty(): void
    {
        $this->gam(false);

        $a = $this->slot('LoveunoA');
        $this->assertStringContainsString('class="ad-box"', $a);
        $this->assertStringContainsString('支持愛諾園', $a);
        $this->assertStringNotContainsString('data-gpt-unit', $a);
        $this->assertSame('', trim($this->slot('LoveunoB')));
        $this->assertStringContainsString('支持愛諾園', $this->slot());   // 沒指定版位＝第一個
    }

    public function test_gam_on_outputs_gpt_containers_with_unit_paths(): void
    {
        $this->gam(true);

        $a = $this->slot('LoveunoA');
        $this->assertStringContainsString('id="div-gpt-ad-LoveunoA"', $a);
        $this->assertStringContainsString('data-gpt-unit="/1002710/LoveunoA"', $a);
        $this->assertStringContainsString('<p class="ad-label">廣告</p>', $a);
        $this->assertStringNotContainsString('支持愛諾園', $a);
        $this->assertStringNotContainsString('<script', $a);   // 不寫行內 script，交給 js/ads.js

        $b = $this->slot('LoveunoB');
        $this->assertStringContainsString('id="div-gpt-ad-LoveunoB"', $b);
        $this->assertStringContainsString('data-gpt-unit="/1002710/LoveunoB"', $b);
        $this->assertStringContainsString('ad-slot-b', $b);
    }

    public function test_unknown_unit_outputs_nothing_and_bad_network_falls_back(): void
    {
        $this->gam(true);
        $this->assertSame('', trim($this->slot('Evil"><script>alert(1)</script>')));
        $this->assertSame('', trim($this->slot('LoveunoC')));

        config(['loveuno.gam.network' => '1002710/x']);
        $this->assertStringContainsString('支持愛諾園', $this->slot('LoveunoA'));
        $this->assertStringNotContainsString('data-gpt-unit', $this->slot('LoveunoA'));
    }

    private function wall(): string
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $this->actingAs($u)->get('/')->assertOk()->getContent();
    }

    public function test_wall_with_gam_on_has_two_slots_and_loads_gpt_once(): void
    {
        $this->gam(true);
        $html = $this->wall();

        $this->assertSame(1, substr_count($html, 'id="div-gpt-ad-LoveunoA"'));
        $this->assertSame(1, substr_count($html, 'id="div-gpt-ad-LoveunoB"'));
        $this->assertSame(1, substr_count($html, 'https://securepubads.g.doubleclick.net/tag/js/gpt.js'));
        $this->assertSame(1, substr_count($html, 'js/ads.js'));
        $this->assertLessThan(strpos($html, 'div-gpt-ad-LoveunoB'), strpos($html, 'div-gpt-ad-LoveunoA'));   // A 在上、B 在下
        // 兩個廣告都在右欄最下面：排在心情日記牆、歡迎新朋友之後（熊叔叔 12/1「廣告不要干擾主要功能」）
        $this->assertGreaterThan(strpos($html, '心情日記牆'), strpos($html, 'div-gpt-ad-LoveunoA'));
        $this->assertGreaterThan(strpos($html, 'class="home-side"'), strpos($html, 'div-gpt-ad-LoveunoA'));
        $this->assertSame(0, substr_count(substr($html, strpos($html, 'div-gpt-ad-LoveunoA')), 'welcome-new'));
    }

    public function test_wall_with_gam_off_does_not_load_google_scripts(): void
    {
        $this->gam(false);
        $html = $this->wall();

        $this->assertStringNotContainsString('doubleclick.net', $html);
        $this->assertStringNotContainsString('js/ads.js', $html);
        $this->assertSame(1, substr_count($html, 'class="ad-box"'));
    }
}
