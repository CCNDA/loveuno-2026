<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use App\Support\LuEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 日記內文、日記留言加愛諾園表情（熊叔叔 2026-12-23 TG「甲 表情也加到日記和留言」）：
// 跟紙條同一套——資料庫存代碼 [lu:char-amen]，顯示時換小圖，摘要用〔中文名〕，舊站回寫照存代碼（12/19 決定「舊站顯示代碼即可」）。
class DiaryEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const AMEN = '<img class="lu-emoji" src="';

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author, string $body): Diary
    {
        return $author->diaries()->create([
            'title' => '今天', 'body' => $body, 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
    }

    public function test_rich_escapes_links_and_turns_codes_into_images(): void
    {
        $out = LuEmoji::rich("<b>感謝</b>[lu:char-amen]\nhttps://youtu.be/abc[lu:obj-bible] [lu:char-nope]");
        $this->assertStringContainsString('&lt;b&gt;感謝&lt;/b&gt;', $out);
        $this->assertStringNotContainsString('<b>', $out);
        $this->assertStringContainsString('alt="阿們"', $out);
        $this->assertStringContainsString('alt="聖經"', $out);
        // 緊貼網址的表情代碼不會被吃進連結
        $this->assertStringContainsString('<a href="https://youtu.be/abc" target="_blank"', $out);
        $this->assertStringNotContainsString('[lu:obj-bible]"', $out);
        // 不認得的代碼照原字
        $this->assertStringContainsString('[lu:char-nope]', $out);
        $this->assertSame(2, substr_count($out, self::AMEN));
    }

    public function test_diary_body_and_comments_show_images_everywhere_and_db_keeps_code(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫日記的人');
        $this->befriend($me, $author);
        $d = $this->diary($author, '平安[lu:char-peace]大家');
        $c = new DiaryComment(['body' => '加油[lu:char-cheer]']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $me->id])->save();

        $show = $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString('alt="平安"', $show, '單篇內文');
        $this->assertStringContainsString('alt="加油"', $show, '單篇留言');
        $this->assertStringNotContainsString('平安[lu:char-peace]大家', $show); // 面板上本來就有代碼（data-emoji），只看內文

        $tab = $this->actingAs($me)->get(route('members.show', $author) . '?tab=diary')->assertOk()->getContent();
        $this->assertStringContainsString('alt="平安"', $tab, '個人頁日記牆內文');
        $this->assertStringContainsString('alt="加油"', $tab, '個人頁牆上留言');

        $wall = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('alt="平安"', $wall, '首頁日記牆內文');

        $this->assertSame('平安[lu:char-peace]大家', DB::table('diaries')->where('id', $d->id)->value('body'));
        $this->assertSame('加油[lu:char-cheer]', DB::table('diary_comments')->where('id', $c->id)->value('body'));
    }

    public function test_my_diary_list_excerpt_uses_chinese_names(): void
    {
        $me = $this->member('我');
        $this->diary($me, '早安[lu:char-good_morning]今天好');
        $list = $this->actingAs($me)->get('/diaries?mine=1')->assertOk()->getContent();
        $this->assertStringContainsString('早安〔早安〕今天好', $list);
        $this->assertStringNotContainsString('[lu:char-good_morning]', $list);
    }

    public function test_comment_form_has_the_picker_and_diary_body_form_not_yet(): void
    {
        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);

        $d = $this->diary($other, '內容');
        $show = $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertSame(1, substr_count($show, 'data-emoji-for="body"'), '日記內頁留言框');
        $this->assertSame(96, substr_count($show, 'data-emoji="[lu:'));
        $this->assertStringContainsString('aria-controls="emoji-body"', $show);
        $this->assertStringContainsString('js/emoji-picker.js', $show);
        $this->assertStringNotContainsString(' popover', $show, '面板不用 popover（不蓋住輸入框）');

        // 日記本文有草稿自動存、預覽，先不加（等小秘確認做法）
        $this->assertStringNotContainsString('data-emoji-for', $this->actingAs($me)->get(route('diaries.create'))->getContent());
    }

    public function test_length_counts_each_emoji_as_one_character(): void
    {
        $this->assertSame(3, LuEmoji::length('[lu:obj-dove][lu:obj-dove]a'));
        $this->assertSame(0, LuEmoji::length(null));
        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);
        $d = $this->diary($other, '內容');

        // 留言上限 500 字：499 字＋1 個表情＝500 字，實際長度遠超過 500 也收
        $ok = str_repeat('好', 499) . '[lu:char-amen]';
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => $ok, 'from' => 'show'])->assertSessionHasNoErrors();
        $this->assertSame($ok, DiaryComment::where('diary_id', $d->id)->value('body'));
        // 501 字就擋
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => $ok . '好', 'from' => 'show'])
            ->assertSessionHasErrors('body');
        $this->assertSame(1, DiaryComment::where('diary_id', $d->id)->count());
    }

    public function test_posting_codes_saves_them_and_outbox_carries_the_code(): void
    {
        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);
        config(['loveuno.beta_audit' => true]); // 公測站才排回寫（BetaAuditTest 同做法）

        $this->actingAs($me)->post('/diaries', ['title' => '感恩', 'body' => '感恩[lu:char-grateful]', 'visibility' => 'public'])->assertRedirect();
        $d = Diary::where('title', '感恩')->firstOrFail();
        $this->assertSame('感恩[lu:char-grateful]', $d->body);
        $payload = DB::table('legacy_outbox')->where('model', 'Diary')->where('record_id', (string) $d->id)->value('payload');
        $this->assertNotNull($payload);
        $this->assertStringContainsString('[lu:char-grateful]', json_decode($payload, true)['body']);

        $this->actingAs($other)->post(route('diaries.comments.store', $d), ['body' => '抱抱[lu:char-hug]', 'from' => 'show'])->assertRedirect();
        $this->assertSame('抱抱[lu:char-hug]', DiaryComment::where('diary_id', $d->id)->value('body'));
    }
}
