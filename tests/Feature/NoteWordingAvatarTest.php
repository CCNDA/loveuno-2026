<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 熊叔叔 2026-12-01 晚上 TG：紙條清單「本人沒有顯示都顯示成我的」（頭像）、「情書清單應該要改成紙條清單」、頁尾 Oursweb 換成屬靈共同書目
// Asana 1221053769578064、1221054218817081
class NoteWordingAvatarTest extends TestCase
{
    use RefreshDatabase;

    // 測試會員都沒有照片：頭像是名字的第一個字（partials/avatar），所以看字就知道放的是誰的頭像
    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function note(User $from, User $to, string $title): Note
    {
        $n = new Note(['body' => $title . ' 的內文', 'title' => $title]);
        $n->sender_id = $from->id;
        $n->recipient_id = $to->id;
        $n->save();

        return $n;
    }

    // 清單裡某一列的 HTML（從這張紙條的勾選框到下一個 </li>）
    private function row(string $html, Note $n): string
    {
        $i = strpos($html, 'id="del-' . $n->id . '"');
        $this->assertNotFalse($i, '清單裡找不到這張紙條');

        return substr($html, $i, strpos($html, '</li>', $i) - $i);
    }

    public function test_letter_list_shows_my_avatar_on_notes_i_sent_and_theirs_on_notes_i_received(): void
    {
        $me = $this->member('我自己');
        $other = $this->member('布雷克');
        $this->befriend($me, $other);
        $sent = $this->note($me, $other, '我寄的');
        $got = $this->note($other, $me, '他寄的');

        $html = $this->actingAs($me)->get(route('notes.index'))->assertOk()->getContent();

        $sentRow = $this->row($html, $sent);
        $this->assertStringContainsString('寄給 布雷克', $sentRow);
        $this->assertStringContainsString('aria-hidden="true">我</span>', $sentRow, '自己寄的那一列要放自己的頭像');
        $this->assertStringNotContainsString('aria-hidden="true">布</span>', $sentRow, '自己寄的那一列不該放對方的頭像');

        $gotRow = $this->row($html, $got);
        $this->assertStringContainsString('aria-hidden="true">布</span>', $gotRow, '對方寄的那一列放對方的頭像');
        $this->assertStringNotContainsString('aria-hidden="true">我</span>', $gotRow);
    }

    public function test_note_screens_say_note_not_love_letter(): void
    {
        $me = $this->member('我自己');
        $other = $this->member('布雷克');
        $this->befriend($me, $other);

        $empty = $this->actingAs($me)->get(route('notes.index'))->assertOk()->getContent();
        $this->assertStringContainsString('紙條清單', $empty);
        $this->assertStringContainsString('還沒有紙條', $empty);

        $this->note($other, $me, '有一張');
        $list = $this->actingAs($me)->get(route('notes.index'))->assertOk()->getContent();
        $this->assertStringContainsString('封新紙條未讀', $list);
        $thread = $this->actingAs($me)->get(route('notes.show', $other))->assertOk()->getContent();
        $this->assertStringContainsString('回紙條清單', $thread);

        foreach ([$empty, $list, $thread] as $page) {
            $visible = preg_replace('/<!--.*?-->/s', '', $page);
            $this->assertStringNotContainsString('情書', $visible);
            $this->assertStringNotContainsString('信件清單', $visible);
        }
    }

    public function test_footer_links_to_books_instead_of_oursweb(): void
    {
        $html = $this->get('/faq')->assertOk()->getContent();   // 登入頁是精簡版面、沒有頁尾，所以看常見問題頁

        $this->assertStringContainsString('>屬靈共同書目</a>', $html);
        $this->assertStringContainsString('href="https://books.zh.church/', $html);
        $this->assertStringNotContainsString('>Oursweb</a>', $html);
        $this->assertStringNotContainsString('https://oursweb.net/', $html);
        $this->assertNull(config('loveuno.links.oursweb'));
    }

    // 12/1 23:3x 補：「往來信件，應該是往來紙條」；對方的頭像＋名字要能點到對方的檔案
    public function test_thread_says_notes_and_their_avatar_links_to_profile(): void
    {
        $me = $this->member('我自己');
        $other = $this->member('布雷克');
        $this->befriend($me, $other);
        // 12/2 討論串：對方開的主題＋我在底下的回覆，看的是主題頁
        $root = $this->note($other, $me, '他寄的');
        $this->actingAs($me)->post(route('notes.store', $other), ['thread' => $root->id, 'body' => '我回的'])->assertSessionHasNoErrors();

        $html = $this->actingAs($me)->get(route('notes.thread', $root))->assertOk()->getContent();

        $this->assertStringContainsString('的往來紙條', $html); // 主題頁：h2 是主題標題，「和某某的往來紙條」在標題下面一行
        $this->assertStringContainsString('>回覆紙條</button>', $html);
        foreach (['往來信件', '信件內容', '選一封信', '>回信</button>'] as $old) {
            $this->assertStringNotContainsString($old, $html);
        }
        // 對方寄的那張：頭像和名字包在連到對方檔案的連結裡；我寄的那張沒有這個連結
        $profile = route('members.show', $other);
        $this->assertSame(1, substr_count($html, 'class="note-person" href="' . $profile . '"'));
        $i = strpos($html, 'class="note-person"');
        $link = substr($html, $i, strpos($html, '</a>', $i) - $i);
        $this->assertStringContainsString('aria-hidden="true">布</span>', $link, '頭像要在連結裡面');
        $this->assertStringContainsString('布雷克', $link);
        $this->assertStringNotContainsString('class="note-person" href="' . route('members.show', $me), $html);

        $this->actingAs($me)->get(route('notes.index'))->assertOk()->assertSee('請在左邊選一張紙條')->assertDontSee('選一封信');
    }
}
