<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 生活日記牆：內文只露 3 行，可以就地展開（熊叔叔 2026-11-30 TG「字太多了，應該只有三行就好，需要再展開」）
// 是否超過 3 行要看瀏覽器排版，伺服器端只驗：全文都在、套了 3 行的 class、展開鈕先藏著、有載入量測用的 JS
class WallExpandTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_wall_body_is_full_text_clamped_with_hidden_expand_button(): void
    {
        $me = $this->member('我');
        $other = $this->member('寫長文的人');
        $body = str_repeat('甲', 300) . "第二段\n最後一句話";
        $d = $other->diaries()->create(['title' => '很長的日記', 'body' => $body, 'visibility' => 'public', 'published_on' => now()->toDateString()]);

        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="excerpt wall-body wall-body-clamp" id="wall-body-' . $d->id . '">' . str_repeat('甲', 300) . '第二段\s*最後一句話</p>#u', $html);
        $this->assertStringContainsString('<p class="wall-expand" hidden><button type="button" class="wall-expand-btn read-more" data-wall-expand aria-controls="wall-body-' . $d->id . '" aria-expanded="false">展開全文', $html);
        $this->assertStringContainsString('js/wall-expand.js', $html);
        $this->assertStringNotContainsString('查看更多', $html);
    }
}
