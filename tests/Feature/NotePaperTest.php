<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 熊叔叔 2026-12-11 TG「傳紙條這樣的呈現太生硬，沒有情境」→ 選「乙 真的紙條」；又說「紙條要注意字數多的呈現樣式」
// Asana 1221410916325724
class NotePaperTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function send(User $from, User $to, string $body, ?Note $root = null, ?string $at = null): Note
    {
        $n = new Note(['body' => $body, 'title' => $root ? null : '問候一聲']);
        $n->sender_id = $from->id;
        $n->recipient_id = $to->id;
        if ($root) {
            $n->thread_id = $root->id;
        }
        if ($at) {
            $n->created_at = $at;
        }
        $n->save();

        return $n;
    }

    // 某一張紙條的 <li>…</li>
    private function slip(string $html, Note $n): string
    {
        $i = strpos($html, 'id="note-' . $n->id . '"');
        $this->assertNotFalse($i, '找不到這張紙條');
        $i = strrpos(substr($html, 0, $i), '<li');

        return substr($html, $i, strpos($html, '</li>', $i) - $i);
    }

    public function test_thread_is_paper_slips_with_signature_and_long_notes_marked(): void
    {
        $me = $this->member('我自己');
        $other = $this->member('吐司');
        $this->befriend($me, $other);
        $this->travelTo(now()->setTime(19, 12));
        $root = $this->send($me, $other, "聯誼有收穫嗎？\n我繼續努力改版網站中~~~\n目標一月上線。", null, now()->subDay()->setTime(19, 2)->toDateTimeString());
        $root->read_at = now();
        $root->save();
        $short = $this->send($other, $me, "很趕耶～～\n還沒有，這星期日", $root, now()->setTime(19, 8)->toDateTimeString());
        $long = $this->send($other, $me, str_repeat('這是一段很長的紙條內容，想把最近的心情好好寫下來。', 8), $root);

        $html = $this->actingAs($me)->get(route('notes.thread', $root))->assertOk()->getContent();
        if ($dump = getenv('DUMP_NOTES_HTML')) {
            file_put_contents($dump, $html);
        }

        $this->assertStringContainsString('<ol class="note-list note-paper">', $html);
        $this->assertStringNotContainsString('class="note-kind"', $html, '不再有「主題／回覆」標籤');

        $mine = $this->slip($html, $root);
        $this->assertStringContainsString('note-mine note-root', $mine);
        $this->assertStringNotContainsString('note-long', $mine);
        $this->assertStringContainsString('昨天 19:02', $mine);
        $this->assertStringContainsString('・已讀', $mine);
        $this->assertLessThan(strpos($mine, 'class="note-body"'), strpos($mine, 'class="note-sign"'), '署名在 HTML 裡排在內文前面（報讀先聽到是誰）');

        $this->assertStringContainsString('今天 19:08', $this->slip($html, $short));
        $this->assertStringNotContainsString('note-long', $this->slip($html, $short));

        $l = $this->slip($html, $long);
        $this->assertStringContainsString('note-theirs note-reply note-long', $l, '字多的紙條要另排');
        $this->assertStringContainsString('class="note-person" href="' . route('members.show', $other) . '"', $l, '對方的頭像＋名字仍連到檔案');
        $this->assertStringNotContainsString('・已讀', $l, '對方寄的不顯示已讀');
    }

    public function test_many_lines_count_as_long_even_if_short(): void
    {
        $me = $this->member('我自己');
        $other = $this->member('吐司');
        $this->befriend($me, $other);
        $root = $this->send($me, $other, "一\n二\n三\n四\n五");

        $html = $this->actingAs($me)->get(route('notes.thread', $root))->assertOk()->getContent();

        $this->assertStringContainsString('note-long', $this->slip($html, $root));
    }
}
