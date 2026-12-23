<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use App\Support\LuEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 愛諾園專屬表情：熊叔叔 12/19 TG #11 照建議（① 內嵌小圖 ② 舊站顯示代碼 ③ 先做紙條）；Asana 1221412822361407
class NoteEmojiTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    public function test_every_emoji_has_an_image_file_and_96_in_total(): void
    {
        $n = 0;
        foreach (LuEmoji::SETS as $set => $groups) {
            foreach ($groups as $items) {
                foreach ($items as $name => $label) {
                    $this->assertFileExists(public_path("images/emoji/{$set}/{$name}.webp"), "{$set}/{$name}（{$label}）沒有圖檔");
                    $n++;
                }
            }
        }
        $this->assertSame(96, $n);
        $this->assertCount(48, glob(public_path('images/emoji/char/*.webp')));
        $this->assertCount(48, glob(public_path('images/emoji/obj/*.webp')));
    }

    public function test_html_turns_known_codes_into_inline_images_and_still_escapes(): void
    {
        $html = (string) LuEmoji::html("主日見[lu:char-see_you_sunday]\n<b>x</b>[lu:obj-bible][lu:char-nope][lu:char-amen");

        $this->assertStringContainsString('主日見<img class="lu-emoji" src="' . asset('images/emoji/char/see_you_sunday.webp') . '" alt="主日見" title="主日見" width="28" height="28"', $html);
        $this->assertStringContainsString('alt="聖經"', $html);
        $this->assertStringContainsString('<br />', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
        // 不認得的、沒關好的代碼照原字顯示
        $this->assertStringContainsString('[lu:char-nope]', $html);
        $this->assertStringContainsString('[lu:char-amen', $html);
        $this->assertSame(2, substr_count($html, '<img'));
    }

    public function test_plain_uses_chinese_names(): void
    {
        $this->assertSame('謝謝〔謝謝〕〔蛋糕〕[lu:obj-zzz]', LuEmoji::plain('謝謝[lu:char-thanks][lu:obj-cake][lu:obj-zzz]'));
    }

    public function test_note_thread_shows_images_list_shows_names_and_db_keeps_code(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $this->befriend($a, $b);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '問候', 'body' => '平安[lu:char-peace]<script>'])->assertRedirectContains('/notes/thread/');
        $n = Note::firstOrFail();
        $this->assertSame('平安[lu:char-peace]<script>', $n->body); // 存代碼；舊站同步過去就是這串

        $html = $this->actingAs($b)->get(route('notes.thread', $n))->assertOk()->getContent();
        $this->assertStringContainsString('平安<img class="lu-emoji"', $html);
        $this->assertStringContainsString('alt="平安"', $html);
        $this->assertStringNotContainsString('[lu:char-peace]&lt;script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        $this->actingAs($b)->get('/notes')->assertOk()->assertSee('平安〔平安〕')->assertDontSee('[lu:char-peace]', false);
    }

    public function test_old_note_without_title_uses_names_in_title(): void
    {
        $n = new Note(['body' => '[lu:char-hello]好久不見', 'title' => null]);
        $this->assertSame('〔你好〕好久不見', $n->displayTitle());
    }

    public function test_both_note_forms_have_the_picker_for_the_body(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $this->befriend($a, $b);
        $html = $this->actingAs($a)->get("/notes/{$b->id}")->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-emoji-for="body"'));
        $this->assertSame(96, substr_count($html, 'data-emoji="[lu:'));
        $this->assertStringContainsString('data-emoji="[lu:char-amen]" title="阿們"', $html);
        $this->assertStringContainsString('aria-controls="emoji-body"', $html);
        $this->assertStringContainsString('js/emoji-picker.js', $html);

        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '問候', 'body' => '嗨']);
        $reply = $this->actingAs($a)->get(route('notes.thread', Note::firstOrFail()))->assertOk()->getContent();
        $this->assertSame(1, substr_count($reply, 'data-emoji-for="body"'));
    }

    public function test_note_length_counts_emoji_as_one_and_initial_counter_matches(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $this->befriend($a, $b);
        // 熊叔叔 12/23 截圖：2 個表情顯示 26/1000 → 現在算 2 字
        $ok = str_repeat('好', 998) . '[lu:obj-dove][lu:obj-dove]';
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '問候', 'body' => $ok])->assertSessionHasNoErrors();
        $this->assertSame($ok, Note::firstOrFail()->body);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '再一次', 'body' => $ok . '好'])->assertSessionHasErrors('body');
        $this->assertSame(1, Note::count());

        // 送出被擋回來時，字數初值也照同一條規則
        $html = $this->actingAs($a)->withSession(['_old_input' => ['body' => '[lu:obj-dove][lu:obj-dove]']])->get("/notes/{$b->id}")->getContent();
        $this->assertStringContainsString('<span>2</span>/1000', $html);
    }
}
