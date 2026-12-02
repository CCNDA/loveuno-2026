<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 新紙條標題必填、回覆可不填（不填自動帶「Re: 原標題」）
// 熊叔叔 2026-12-01「紙條回覆就不一定要打標題，新紙條才要」→ 12/2 按鈕定案；Asana 1221053769578064
class NoteTitleRuleTest extends TestCase
{
    use RefreshDatabase;

    private function pair(): array
    {
        $out = [];
        foreach (['甲', '乙'] as $name) {
            $u = User::factory()->create(['name' => $name]);
            Profile::create(['user_id' => $u->id, 'gender' => '女']);
            $out[] = $u;
        }
        $this->befriend(...$out);

        return $out;
    }

    public function test_first_note_needs_a_title(): void
    {
        [$a, $b] = $this->pair();

        $this->actingAs($a)->post(route('notes.store', $b), ['body' => '沒有標題的第一張'])->assertSessionHasErrors(['title' => '第一張紙條請寫個標題。']);
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '   ', 'body' => '只有空白的標題'])->assertSessionHasErrors('title');
        $this->assertSame(0, Note::count());

        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '第一次打招呼', 'body' => '你好'])->assertSessionHasNoErrors();
        $this->assertSame('第一次打招呼', Note::sole()->title);
    }

    public function test_reply_without_title_gets_re_prefix_and_does_not_stack(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);

        // 乙回覆不填標題（乙自己從沒寄過，但兩人之間已經有紙條，所以算回覆）
        $this->actingAs($b)->post(route('notes.store', $a), ['body' => '好啊'])->assertSessionHasNoErrors();
        $this->assertSame('Re: 週末聚會', Note::latest('id')->first()->title);

        // 再回一次：不會變成 Re: Re:
        $this->actingAs($a)->post(route('notes.store', $b), ['body' => '那約幾點'])->assertSessionHasNoErrors();
        $this->assertSame('Re: 週末聚會', Note::latest('id')->first()->title);

        // 回覆時自己寫標題：照自己寫的
        $this->actingAs($b)->post(route('notes.store', $a), ['title' => '改時間', 'body' => '我晚點到'])->assertSessionHasNoErrors();
        $this->assertSame('改時間', Note::latest('id')->first()->title);
        $this->assertSame(4, Note::count());
    }

    public function test_re_title_is_cut_to_twenty_characters(): void
    {
        [$a, $b] = $this->pair();
        $long = str_repeat('長', 20);
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => $long, 'body' => 'x'])->assertSessionHasNoErrors();
        $this->actingAs($b)->post(route('notes.store', $a), ['body' => 'y'])->assertSessionHasNoErrors();

        $t = Note::latest('id')->first()->title;
        $this->assertSame(20, mb_strlen($t));
        $this->assertStringStartsWith('Re: 長', $t);
    }

    // 以前的紙條沒有標題（舊站搬來的）：回覆沒填標題就留空，不拿對方的內文當我的標題（小布 2026-12-02 審查建議）
    public function test_reply_to_untitled_old_note_keeps_title_empty(): void
    {
        [$a, $b] = $this->pair();
        $old = new Note(['body' => '舊站搬來的紙條沒有標題', 'title' => null]);
        $old->sender_id = $a->id;
        $old->recipient_id = $b->id;
        $old->save();

        $this->actingAs($b)->post(route('notes.store', $a), ['body' => '收到'])->assertSessionHasNoErrors();
        $reply = Note::latest('id')->first();
        $this->assertSame('', (string) $reply->title);
        $this->assertSame('收到', $reply->displayTitle(), '畫面上顯示的是自己內文的開頭');
    }

    public function test_forms_mark_title_required_only_for_first_note(): void
    {
        [$a, $b] = $this->pair();

        $first = $this->actingAs($a)->get(route('notes.show', $b))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input id="title"[^>]*\srequired\b/', $first);
        $this->assertStringNotContainsString('回覆可以不填', $first);

        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '開頭', 'body' => 'x']);
        $reply = $this->actingAs($b)->get(route('notes.show', $a))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<input id="title"[^>]*\srequired\b/', $reply);
        $this->assertStringContainsString('回覆可以不填', $reply);
    }
}
