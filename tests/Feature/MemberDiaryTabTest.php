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

    // 12/2 熊叔叔「沒有跟首頁的日記牆一致」：分頁上的卡片可以直接阿們、開關留言、留言，送出後回到這一分頁
    public function test_diary_tab_cards_have_inline_amen_comments_and_return_here(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫心情日記的人');
        $this->befriend($me, $author);
        $d = $author->diaries()->create(['title' => '今天的感謝', 'body' => '內文', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $c = new \App\Models\DiaryComment(['body' => '原本就有的留言']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $author->id])->save();
        $tab = route('members.show', ['user' => $author->id, 'tab' => 'diary']);

        $html = $this->actingAs($me)->get($tab)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<form method="POST" action="[^"]*/diaries/' . $d->id . '/pray" data-pray-inline data-allow-resubmit>#', $html);
        $this->assertStringContainsString('<input type="hidden" name="from" value="member">', $html);
        $this->assertMatchesRegularExpression('/data-comments-toggle aria-controls="wall-comments-list-' . $d->id . '" aria-expanded="false"/', $html);
        $this->assertMatchesRegularExpression('#<div id="wall-comments-list-' . $d->id . '" class="comment-all"\s+hidden\s*>#', $html);
        $this->assertStringContainsString('原本就有的留言', $html);
        $this->assertStringContainsString(route('diaries.show', $d), $html, '標題還是連到單篇');
        $this->assertStringNotContainsString('看留言、說阿們', $html);

        // 阿們（沒有 JS 的表單送出）：回到這一分頁的這一張
        $this->actingAs($me)->post(route('diaries.pray', $d), ['from' => 'member'])->assertRedirect($tab . '#d' . $d->id);
        $this->assertSame(1, $d->prayers()->count());
        // 留言：回到這一分頁、那一張展開
        $res = $this->actingAs($me)->post(route('diaries.comments.store', $d), ['from' => 'member', 'body' => '我在會員頁留的'])->assertRedirect($tab . '#d' . $d->id);
        $after = $this->actingAs($me)->get($res->headers->get('Location'))->getContent();
        $this->assertStringContainsString('我在會員頁留的', $after);
        $this->assertMatchesRegularExpression('/aria-controls="wall-comments-list-' . $d->id . '" aria-expanded="true"/', $after);
        // 留言沒填：錯誤顯示在這一分頁
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['from' => 'member', 'body' => ''])->assertRedirect($tab . '#d' . $d->id)
            ->assertSessionHasErrorsIn('comment' . $d->id, ['body']);
        // 第 2 頁送出回第 2 頁
        $this->actingAs($me)->post(route('diaries.pray', $d), ['from' => 'member', 'page' => 2])
            ->assertRedirect(route('members.show', ['user' => $author->id, 'tab' => 'diary', 'page' => 2]) . '#d' . $d->id);
    }
}
