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

        // 刪除鈕給讀屏軟體的留言摘要念中文名、不念代碼（小布 12/23 複審第 3 項）
        $mine = $this->actingAs($me)->get(route('diaries.show', $d))->getContent();
        $this->assertStringContainsString('（看的人：加油〔加油〕）', $mine);
        $this->assertStringNotContainsString('：加油[lu:char-cheer]', $mine);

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

    public function test_comment_form_has_the_picker(): void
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
    }

    // 熊叔叔 12/23 TG「甲 兩個都要加」：日記本文寫作框（寫日記頁、首頁對話框、編輯）＋首頁牆每篇的快速留言（整頁共用一個面板）
    public function test_diary_body_forms_and_wall_quick_comments_have_the_picker(): void
    {
        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);
        $d1 = $this->diary($other, '第一篇');
        $d2 = $this->diary($other, '第二篇');

        $create = $this->actingAs($me)->get(route('diaries.create'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($create, 'data-emoji-for="body"'), '寫日記頁');
        $this->assertStringContainsString('data-max-bytes="' . \App\Rules\LuMax::MAX_BYTES . '"', $create, '計數器知道位元組上限（小布複審第 4 項）');
        $this->assertStringContainsString('js/emoji-picker.js', $create);

        $edit = $this->actingAs($other)->get(route('diaries.edit', $d1))->assertOk()->getContent();
        $this->assertSame(1, substr_count($edit, 'data-emoji-for="body"'), '編輯日記');

        $wall = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertSame(1, substr_count($wall, 'data-emoji-for="w-body"'), '首頁寫日記對話框');
        $this->assertSame(1, substr_count($wall, 'data-emoji-shared'), '快速留言整頁只有一個共用面板');
        $this->assertSame(1, substr_count($wall, 'id="emoji-shared"'));
        $this->assertSame(288, substr_count($wall, 'data-emoji="[lu:'), '對話框標題 96＋內文 96＋共用 96（12/24 標題也有表情面板；面板藏著時圖是 lazy、不會先下載），不是每篇一份');
        $this->assertStringContainsString('data-emoji-target="comment-body-' . $d1->id . '"', $wall);
        $this->assertStringContainsString('data-emoji-target="comment-body-' . $d2->id . '"', $wall);
        $this->assertStringContainsString('js/emoji-picker.js', $wall);

        $tab = $this->actingAs($me)->get(route('members.show', $other) . '?tab=diary')->assertOk()->getContent();
        $this->assertSame(1, substr_count($tab, 'data-emoji-shared'), '個人頁日記牆也共用一個面板');
        $this->assertStringContainsString('data-emoji-target="comment-body-' . $d1->id . '"', $tab);
        $this->assertStringContainsString('js/emoji-picker.js', $tab);
    }

    public function test_diary_body_and_draft_count_emoji_as_one_and_keep_codes(): void
    {
        $me = $this->member('我');
        $ok = str_repeat('好', 9999) . '[lu:char-amen]';
        $this->actingAs($me)->patchJson(route('diaries.draft.patch'), ['title' => '草稿', 'body' => '早安[lu:char-good_morning]', 'visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokenEmo1'])->assertOk();
        $this->assertSame('早安[lu:char-good_morning]', \App\Models\DiaryDraft::where('user_id', $me->id)->value('body'), '草稿存代碼');
        $this->actingAs($me)->get(route('diaries.create'))->assertOk()->assertSee('早安[lu:char-good_morning]', false); // 帶回草稿：textarea 是代碼，JS 再畫成圖

        $this->actingAs($me)->post('/diaries', ['title' => '滿', 'body' => $ok, 'visibility' => 'public'])->assertSessionHasNoErrors();
        $this->assertSame($ok, Diary::where('title', '滿')->value('body'));
        $this->actingAs($me)->post('/diaries', ['title' => '超過', 'body' => $ok . '好', 'visibility' => 'public'])->assertSessionHasErrors('body');
        $this->assertSame(0, Diary::where('title', '超過')->count());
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

    // 小布 12/23 審 5fbd1a2 第 2 項：表單送出時換行是 \r\n；前端算 1 字，後端也要算 1 字，存檔也統一成 \n
    public function test_crlf_counts_as_one_and_is_stored_as_lf(): void
    {
        $this->assertSame(3, LuEmoji::length("a\r\nb"));
        $this->assertSame(3, LuEmoji::length("a\rb"));
        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);
        $d = $this->diary($other, '內容');

        // 490 字＋10 個 \r\n＝500 字：收；存成 \n
        $body = str_repeat(str_repeat('好', 49) . "\r\n", 10);
        $this->assertSame(500, LuEmoji::length($body));
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => $body, 'from' => 'show'])->assertSessionHasNoErrors();
        $saved = DiaryComment::where('diary_id', $d->id)->value('body');
        $this->assertStringNotContainsString("\r", $saved);

        $this->actingAs($me)->post('/diaries', ['title' => '換行', 'body' => "第一行\r\n第二行", 'visibility' => 'public'])->assertSessionHasNoErrors();
        $this->assertSame("第一行\n第二行", Diary::where('title', '換行')->value('body'));
        $this->actingAs($me)->patchJson(route('diaries.draft.patch'), ['title' => '草稿換行', 'body' => "甲\r\n乙", 'visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokenCrlf'])->assertOk();
        $this->assertSame("甲\n乙", \App\Models\DiaryDraft::where('user_id', $me->id)->value('body'));
    }

    // 小布第 3 項：只有白名單代碼算 1 字；格式對但不認得的照字元數算（不然可以用超長假代碼塞爆）
    public function test_unknown_codes_count_by_characters(): void
    {
        $this->assertSame(14, LuEmoji::length('[lu:char-nope]'));
        $this->assertSame(1, LuEmoji::length('[lu:char-amen]'));
        $fake = '[lu:char-' . str_repeat('a', 50) . ']';
        $this->assertSame(60, LuEmoji::length($fake));

        $me = $this->member('我');
        $other = $this->member('朋友');
        $this->befriend($me, $other);
        $d = $this->diary($other, '內容');
        // 10 個假代碼＝600 字 > 500：擋
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => str_repeat($fake, 10), 'from' => 'show'])->assertSessionHasErrors('body');
        // 486 字＋不認得的 14 字＝500：收；再多 1 字擋
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => str_repeat('好', 486) . '[lu:char-nope]', 'from' => 'show'])->assertSessionHasNoErrors();
        $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => str_repeat('好', 487) . '[lu:char-nope]', 'from' => 'show'])->assertSessionHasErrors('body');
        $this->assertSame(1, DiaryComment::where('diary_id', $d->id)->count());
    }
}
