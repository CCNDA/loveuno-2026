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

    private function wallWith(int $count, bool $more = false, int $page = 1): string
    {
        $me = User::factory()->create();
        Profile::create(['user_id' => $me->id, 'gender' => '女', 'birth_year' => 1990]);
        $other = User::factory()->create();
        Profile::create(['user_id' => $other->id, 'gender' => '男', 'birth_year' => 1990]);
        foreach (range(1, $count) as $i) {
            $other->diaries()->create(['title' => '牆廣告測試' . $i, 'body' => '內容', 'visibility' => 'public', 'is_prayer' => false,
                'published_on' => now()->subDays(40 - $i)->toDateString()]);
        }

        return $this->actingAs($me)->get('/?kind=diary' . ($page > 1 ? '&page=' . $page : ''), $more ? ['X-Wall-More' => '1'] : [])->assertOk()->getContent();
    }

    // 2026-12-07 熊叔叔 TG：日記牆每 10 篇一格廣告，手機 1 個、電腦 2 個橫排
    public function test_wall_feed_ad_after_every_ten_diaries(): void
    {
        $this->gam(true);
        $html = $this->wallWith(12);

        $this->assertSame(1, substr_count($html, 'class="wall-ad"'));                       // 第一批 10 篇 → 1 格
        $this->assertStringContainsString('id="div-gpt-ad-feed1-a"', $html);
        $this->assertStringContainsString('id="div-gpt-ad-feed1-b" class="ad-gpt wall-ad-wide" data-gpt-unit="/1002710/LoveunoB"', $html);
        $this->assertStringContainsString('id="div-gpt-ad-feed1-a" class="ad-gpt" data-gpt-unit="/1002710/LoveunoA"', $html);
        // 插在第 10 篇（牆廣告測試3）後面、載入更多之前
        $this->assertGreaterThan(strpos($html, '牆廣告測試3'), strpos($html, 'div-gpt-ad-feed1-a'));
        $this->assertLessThan(strpos($html, 'data-wall-more'), strpos($html, 'div-gpt-ad-feed1-a'));
        $this->assertSame(1, substr_count($html, 'id="div-gpt-ad-LoveunoA"'));              // 右欄那兩個照舊
        $this->assertSame(1, substr_count($html, 'gpt.js'));
    }

    public function test_wall_feed_ad_numbering_continues_on_next_batch(): void
    {
        $this->gam(true);
        $more = $this->wallWith(20, true, 2);

        $this->assertStringContainsString('id="div-gpt-ad-feed2-a"', $more);                // 第 20 篇後面是第 2 格
        $this->assertStringNotContainsString('div-gpt-ad-feed1-', $more);
        $this->assertSame(1, substr_count($more, 'class="wall-ad"'));
    }

    public function test_wall_feed_ad_not_shown_when_fewer_than_ten_or_gam_off(): void
    {
        $this->gam(true);
        $this->assertStringNotContainsString('class="wall-ad"', $this->wallWith(9));
    }

    public function test_wall_feed_ad_hidden_when_gam_off(): void
    {
        $this->gam(false);
        $html = $this->wallWith(12);
        $this->assertStringNotContainsString('class="wall-ad"', $html);
        $this->assertSame(1, substr_count($html, 'class="ad-box"'));                         // 奉獻支持只有右欄那一格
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
