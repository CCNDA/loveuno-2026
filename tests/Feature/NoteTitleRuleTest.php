<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 新紙條標題必填、回覆不用標題（存成「Re: 主題的標題」）
// 熊叔叔 2026-12-01「紙條回覆就不一定要打標題，新紙條才要」→ 12/2 按鈕定案；
// 12/2 改討論串（「新議題和回覆是要切開」）後：新紙條＝沒帶 thread 的，一律要標題；回覆＝帶 thread 的，沒有標題欄。Asana 1221053769578064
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

    public function test_new_note_needs_a_title(): void
    {
        [$a, $b] = $this->pair();

        $this->actingAs($a)->post(route('notes.store', $b), ['body' => '沒有標題的新紙條'])->assertSessionHasErrors(['title' => '新紙條請寫個標題。']);
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '   ', 'body' => '只有空白的標題'])->assertSessionHasErrors('title');
        $this->assertSame(0, Note::count());

        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '第一次打招呼', 'body' => '你好'])->assertSessionHasNoErrors();
        $this->assertSame('第一次打招呼', Note::sole()->title);
    }

    public function test_reply_gets_re_prefix_and_does_not_stack(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();

        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊'])->assertSessionHasNoErrors();
        $this->assertSame('Re: 週末聚會', Note::latest('id')->first()->title);

        // 再回一次：不會變成 Re: Re:
        $this->actingAs($a)->post(route('notes.store', $b), ['thread' => $root->id, 'body' => '那約幾點'])->assertSessionHasNoErrors();
        $this->assertSame('Re: 週末聚會', Note::latest('id')->first()->title);

        // 回覆時就算硬帶標題進來也不採用（回覆沒有標題欄）
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'title' => '改時間', 'body' => '我晚點到'])->assertSessionHasNoErrors();
        $this->assertSame('Re: 週末聚會', Note::latest('id')->first()->title);
        $this->assertSame(4, Note::where('thread_id', $root->id)->count());
    }

    public function test_re_title_is_cut_to_twenty_characters(): void
    {
        [$a, $b] = $this->pair();
        $long = str_repeat('長', 20);
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => $long, 'body' => 'x'])->assertSessionHasNoErrors();
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => Note::sole()->id, 'body' => 'y'])->assertSessionHasNoErrors();

        $t = Note::latest('id')->first()->title;
        $this->assertSame(20, mb_strlen($t));
        $this->assertStringStartsWith('Re: 長', $t);
    }

    // 主題沒有標題（舊站搬來的）：回覆的標題留空，不拿對方的內文當我的標題（小布 2026-12-02 審查建議）
    public function test_reply_to_untitled_old_note_keeps_title_empty(): void
    {
        [$a, $b] = $this->pair();
        $old = new Note(['body' => '舊站搬來的紙條沒有標題', 'title' => null]);
        $old->sender_id = $a->id;
        $old->recipient_id = $b->id;
        $old->save();

        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $old->id, 'body' => '收到'])->assertSessionHasNoErrors();
        $reply = Note::latest('id')->first();
        $this->assertSame($old->id, $reply->thread_id);
        $this->assertSame('', (string) $reply->title);
        $this->assertSame('收到', $reply->displayTitle(), '畫面上顯示的是自己內文的開頭');
    }

    public function test_new_note_forms_always_mark_title_required(): void
    {
        [$a, $b] = $this->pair();

        $first = $this->actingAs($a)->get(route('notes.show', $b))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input id="title"[^>]*\srequired\b/', $first);

        // 已經有往來了：寫新紙條的地方（紙條頁、個人頁對話框）標題還是必填，也不再有「回覆可以不填」的說明
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '開頭', 'body' => 'x']);
        $again = $this->actingAs($b)->get(route('notes.show', $a))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input id="title"[^>]*\srequired\b/', $again);
        $this->assertStringNotContainsString('回覆可以不填', $again);
        $dialog = $this->actingAs($b)->get(route('members.show', $a))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input id="n-title"[^>]*\srequired\b/', $dialog);
        $this->assertStringNotContainsString('回覆可以不填', $dialog);
    }
}
