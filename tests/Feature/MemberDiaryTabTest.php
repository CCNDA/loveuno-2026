<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 會員頁「心情日記」分頁用心情日記牆的樣子呈現，不用點進去才看得到內容（熊叔叔 2026-11-30 TG）
class MemberDiaryTabTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_diary_tab_shows_body_inline(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫心情日記的人');
        $d = $author->diaries()->create(['title' => '今天的感謝', 'body' => "第一行內文\n第二行內文", 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $hidden = $author->diaries()->create(['title' => '私密的', 'body' => '不給別人看', 'visibility' => 'private', 'published_on' => now()->toDateString()]);

        $html = $this->actingAs($me)->get(route('members.show', $author) . '?tab=diary')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="excerpt wall-body wall-body-clamp" id="wall-body-' . $d->id . '">第一行內文\s*第二行內文</p>#u', $html);
        $this->assertStringContainsString('aria-controls="wall-body-' . $d->id . '"', $html);
        $this->assertStringContainsString(route('diaries.show', $d), $html);
        $this->assertStringContainsString('js/wall-expand.js', $html);
        $this->assertStringNotContainsString('不給別人看', $html);
    }
}
