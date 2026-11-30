<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 生活日記牆：文字多一點、可以就地展開（熊叔叔 2026-11-30 TG）
class WallExpandTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_long_diary_shows_400_chars_and_expand_button(): void
    {
        $me = $this->member('我');
        $other = $this->member('寫長文的人');
        // 前 400 字是「甲」，後面接一段只在展開後才看得到的「隱藏的結尾」
        $body = str_repeat('甲', 400) . "第二段\n隱藏的結尾";
        $d = $other->diaries()->create(['title' => '很長的日記', 'body' => $body, 'visibility' => 'public', 'published_on' => now()->toDateString()]);

        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString(str_repeat('甲', 400) . '<span class="wall-ellipsis">…</span>', $html);
        $this->assertMatchesRegularExpression('#<span class="wall-more-text" hidden>第二段\s*隱藏的結尾</span>#u', $html);
        $this->assertStringContainsString('data-wall-expand aria-controls="wall-body-' . $d->id . '" aria-expanded="false">展開全文', $html);
        $this->assertStringContainsString('js/wall-expand.js', $html);
        $this->assertStringNotContainsString('查看更多', $html);
    }

    public function test_short_diary_has_no_expand_button(): void
    {
        $me = $this->member('我');
        $other = $this->member('寫短文的人');
        $other->diaries()->create(['title' => '短日記', 'body' => str_repeat('乙', 400), 'visibility' => 'public', 'published_on' => now()->toDateString()]);

        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString(str_repeat('乙', 400) . '</p>', $html);
        $this->assertStringNotContainsString('data-wall-expand', $html);
        $this->assertStringNotContainsString('wall-more-text', $html);
    }
}
