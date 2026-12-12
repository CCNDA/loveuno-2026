<?php

namespace Tests\Feature;

use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 日記內文、留言的網址自動變超連結、開新分頁（熊叔叔 2026-12-12 TG「愛諾園日記可以自動加上超連結」「對了要開新視窗」）
class DiaryLinkifyTest extends TestCase
{
    use RefreshDatabase;

    private const A = '<a href="https://youtu.be/LrQnnhAXLt0?si=FuPkYbpKJYwT01XX" target="_blank" rel="noopener noreferrer nofollow ugc">';

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_url_in_diary_body_and_comment_is_a_new_tab_link_everywhere(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫日記的人');
        $this->befriend($me, $author);
        $d = $author->diaries()->create([
            'title' => '節奏生活',
            'body' => "今天最想聽應該是這一首！\nhttps://youtu.be/LrQnnhAXLt0?si=FuPkYbpKJYwT01XX\n\n分享給大家<b>不是粗體</b>",
            'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
        $c = new DiaryComment(['body' => '好聽！https://youtu.be/LrQnnhAXLt0?si=FuPkYbpKJYwT01XX']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $me->id])->save();

        // 單篇：內文一個、留言一個
        $show = $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertSame(2, substr_count($show, self::A), '單篇內文＋留言');
        $this->assertStringContainsString('&lt;b&gt;不是粗體', $show);
        $this->assertStringNotContainsString('<b>不是粗體', $show);

        // 個人頁「心情日記」分頁的日記牆：內文一個、牆上的留言一個
        $tab = $this->actingAs($me)->get(route('members.show', $author) . '?tab=diary')->assertOk()->getContent();
        $this->assertSame(2, substr_count($tab, self::A), '個人頁日記牆內文＋留言');
    }
}
