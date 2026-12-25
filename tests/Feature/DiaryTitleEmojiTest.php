<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use App\Support\LuEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 日記標題也能放愛諾園表情（熊叔叔 2026-12-24 TG「lutt1 是希望大標也能放貼圖」→「lutt5 1/1 前就要」；Asana 1221820255490520）。
// 存代碼、一個表情算 1 字（上限 150）；畫面上的標題換小圖、仍然跳脫；<title>、alt、讀屏用文字、後台訊息用〔中文名〕。
class DiaryTitleEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const IMG = '<img class="lu-emoji" src="';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); // 阿們、留言會寄信給作者：不寄真的信
    }

    private function member(string $name, bool $admin = false): User
    {
        $u = User::factory()->create(['name' => $name]);
        if ($admin) {
            $u->forceFill(['is_admin' => true])->save();
        }
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author, string $title): Diary
    {
        return $author->diaries()->create([
            'title' => $title, 'body' => '內文', 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
    }

    public function test_posting_title_with_codes_stores_codes_and_counts_each_emoji_as_one(): void
    {
        $me = $this->member('我');
        $this->actingAs($me)->post('/diaries', ['title' => '感恩[lu:char-grateful]的一天', 'body' => '內文', 'visibility' => 'public'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('感恩[lu:char-grateful]的一天', DB::table('diaries')->where('user_id', $me->id)->value('title'));

        // 150 個表情（最長的代碼 24 字元 × 150＝3600 字元）：算 150 字，收，欄位裝得下
        $full = str_repeat('[lu:char-see_you_sunday]', 150);
        $this->actingAs($me)->post('/diaries', ['title' => $full, 'body' => '滿', 'visibility' => 'public'])->assertSessionHasNoErrors();
        $this->assertSame($full, DB::table('diaries')->where('body', '滿')->value('title'));
        // 再多 1 字：擋，錯誤在標題
        $this->actingAs($me)->post('/diaries', ['title' => $full . '好', 'body' => '超過', 'visibility' => 'public'])->assertSessionHasErrors('title');
        // 一般文字還是 150 字為限
        $this->actingAs($me)->post('/diaries', ['title' => str_repeat('好', 151), 'body' => '文字超過', 'visibility' => 'public'])->assertSessionHasErrors('title');
        // 不認得的代碼照字元數算
        $this->actingAs($me)->post('/diaries', ['title' => str_repeat('[lu:char-nope]', 11), 'body' => '假代碼', 'visibility' => 'public'])->assertSessionHasErrors('title');
        $this->assertSame(0, DB::table('diaries')->whereIn('body', ['超過', '文字超過', '假代碼'])->count());

        // 修改也一樣
        $d = Diary::where('body', '滿')->first();
        $this->actingAs($me)->put(route('diaries.update', $d), ['title' => '改[lu:obj-bible]', 'body' => '滿', 'visibility' => 'public'])->assertSessionHasNoErrors();
        $this->assertSame('改[lu:obj-bible]', $d->fresh()->title);
    }

    public function test_draft_title_keeps_codes_and_counts_emoji_as_one(): void
    {
        $me = $this->member('我');
        $this->actingAs($me)->patchJson(route('diaries.draft.patch'), ['title' => '草稿[lu:char-amen]', 'body' => '甲', 'visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokTitle1'])->assertOk();
        $this->assertSame('草稿[lu:char-amen]', DB::table('diary_drafts')->where('user_id', $me->id)->value('title'));
        $this->actingAs($me)->patchJson(route('diaries.draft.patch'), ['title' => str_repeat('[lu:char-amen]', 151), 'body' => '甲', 'visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokTitle1'])->assertStatus(422);
        // 寫日記頁帶回草稿：輸入框是代碼（JS 再畫成圖），計數算 1 字
        $create = $this->actingAs($me)->get(route('diaries.create'))->assertOk()->getContent();
        $this->assertStringContainsString('value="草稿[lu:char-amen]"', $create);
        $this->assertMatchesRegularExpression('#id="title-count"[^>]*><span>3</span>/150#', $create);
    }

    public function test_forms_have_a_title_picker_with_logical_limit(): void
    {
        $me = $this->member('我');
        $create = $this->actingAs($me)->get(route('diaries.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-emoji-for="title"', $create);
        $this->assertStringContainsString('data-lu-max="150"', $create);
        $this->assertStringContainsString('maxlength="' . Diary::TITLE_MAX_CHARS . '"', $create);
        $d = $this->diary($me, '舊[lu:char-amen]');
        $this->actingAs($me)->get(route('diaries.edit', $d))->assertOk()->assertSee('data-emoji-for="title"', false);
        // 首頁的寫日記對話框
        $this->actingAs($me)->get('/')->assertOk()->assertSee('data-emoji-for="w-title"', false);
    }

    public function test_title_shows_images_everywhere_and_plain_text_in_title_tag_and_attributes(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫的人');
        $this->befriend($me, $author);
        $d = $this->diary($author, '平安[lu:char-peace]夜');

        $show = $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1>平安' . preg_quote(self::IMG, '#') . '[^>]*alt="平安"[^>]*>夜</h1>#u', $show, '單篇 h1');
        $this->assertStringContainsString('<title>平安〔平安〕夜｜愛諾園</title>', $show, '<title> 用中文名');

        $wall = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="wall-title"><a [^>]*>平安<img class="lu-emoji"[^>]*alt="平安"#u', $wall, '首頁日記牆標題');
        $this->assertStringContainsString('留言給〈平安〔平安〕夜〉', $wall, '快速留言框的隱藏標籤');
        $this->assertStringNotContainsString('平安[lu:char-peace]夜', $wall);

        $tab = $this->actingAs($me)->get(route('members.show', $author) . '?tab=diary')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="wall-title"><a [^>]*>平安<img class="lu-emoji"#u', $tab, '個人頁日記分頁');
        $this->assertStringNotContainsString('平安[lu:char-peace]夜', $tab);

        $mine = $this->actingAs($author)->get('/diaries?mine=1')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]+">平安<img class="lu-emoji"[^>]*alt="平安"#u', $mine, '我的日記列表');

        $del = $this->actingAs($author)->get(route('diaries.delete', $d))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#「平安<img class="lu-emoji"[^>]*>夜」刪掉之後#u', $del, '刪除確認頁');
    }

    public function test_title_is_still_escaped(): void
    {
        $me = $this->member('看的人');
        $author = $this->member('寫的人');
        $this->befriend($me, $author);
        $d = $this->diary($author, '<script>alert(1)</script>[lu:char-amen]"><img src=x onerror=alert(2)>');

        foreach ([route('diaries.show', $d), '/', route('members.show', $author) . '?tab=diary'] as $url) {
            $html = $this->actingAs($me)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert(1)', $html, $url);
            $this->assertStringNotContainsString('<img src=x', $html, $url);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html, $url);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;〔阿們〕', $this->actingAs($me)->get(route('diaries.show', $d))->getContent(), '<title> 也跳脫');
        // 直接看 helper：只有白名單代碼變 <img>
        $out = (string) LuEmoji::title('<b>x</b>[lu:char-amen][lu:char-nope]');
        $this->assertSame(1, substr_count($out, self::IMG));
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $out);
        $this->assertStringContainsString('[lu:char-nope]', $out);
    }

    public function test_bell_texts_show_images(): void
    {
        $author = $this->member('作者');
        $reader = $this->member('讀者');
        $this->befriend($author, $reader);
        $d = $this->diary($author, '早安[lu:char-good_morning]');
        $this->actingAs($reader)->post("/diaries/{$d->id}/pray", ['want' => 'on', 'from' => 'show'])->assertRedirect();
        $c = new DiaryComment(['body' => '好']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $reader->id])->save();
        $p = $this->diary($author, '請代禱[lu:char-praying]');
        $p->forceFill(['is_prayer' => true])->save();
        $this->actingAs($reader)->post("/diaries/{$p->id}/pray", ['want' => 'on', 'from' => 'show'])->assertRedirect();

        $bell = $this->actingAs($author)->get('/')->assertOk()->getContent();
        $img = '<img class="lu-emoji"[^>]*alt="早安"[^>]*>';
        $this->assertMatchesRegularExpression('#讀者 為你的日記〈早安' . $img . '〉說阿們。#u', $bell, '阿們');
        $this->assertMatchesRegularExpression('#讀者 回應了你的日記〈早安' . $img . '〉。#u', $bell, '留言');
        $this->assertMatchesRegularExpression('#讀者 為你的代禱事項〈請代禱<img class="lu-emoji"[^>]*alt="禱告中"[^>]*>〉禱告。#u', $bell, '為你禱告');
        $this->assertStringNotContainsString('〈早安[lu:char-good_morning]〉', $bell);
    }

    public function test_admin_content_heading_shows_images_and_messages_use_names(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $d = $this->diary($author, '哈利路亞[lu:char-hallelujah]');

        $page = $this->actingAs($admin)->get(route('admin.content'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#心情日記〈哈利路亞<img class="lu-emoji"[^>]*alt="哈利路亞"[^>]*>〉</h3>#u', $page);
        $this->assertStringContainsString('（心情日記〈哈利路亞〔哈利路亞〕〉）', $page, '按鈕的讀屏文字用中文名');

        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => '測試'])
            ->assertSessionHas('content_done', fn ($done) => str_contains($done[1] ?? '', '日記〈哈利路亞〔哈利路亞〕〉隱藏了'));
        $detail = json_decode((string) DB::table('admin_actions')->where('action', 'content_hide')->value('detail'), true);
        $this->assertSame('哈利路亞〔哈利路亞〕', $detail['excerpt'] ?? null);
    }

    public function test_title_column_holds_max_chars(): void
    {
        $me = $this->member('我');
        $long = str_repeat('[lu:char-see_you_sunday]', 150);
        $d = $this->diary($me, $long);
        $this->assertSame($long, $d->fresh()->title);
        $this->assertLessThanOrEqual(Diary::TITLE_MAX_CHARS, mb_strlen($long));
    }
}
