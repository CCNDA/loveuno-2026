<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 紙條改成討論串：新紙條＝新主題，回覆掛在主題下面，清單列主題
// 熊叔叔 2026-12-02 TG「紙條應該要類似討論串 新議題和回覆是要切開不是像現在綁一起」
// 「舊的可以歸，一則留言只會有一則回應，應該不難判斷」；Asana 1221053769578064
class NoteThreadTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function pair(): array
    {
        $out = [$this->member('甲'), $this->member('乙')];
        $this->befriend(...$out);

        return $out;
    }

    public function test_new_note_starts_a_topic_and_reply_joins_it(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();
        $this->assertSame($root->id, $root->thread_id, '主題指向自己');

        // 乙在主題底下回覆：不用標題，掛在同一個主題，回到主題頁那一張
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊'])
            ->assertSessionHasNoErrors()->assertRedirect(route('notes.thread', $root->id) . '#note-' . ($root->id + 1));
        $reply = Note::latest('id')->first();
        $this->assertSame($root->id, $reply->thread_id);
        $this->assertSame('Re: 週末聚會', $reply->title);

        // 乙另外寫一張新紙條：是另一個主題
        $this->actingAs($b)->post(route('notes.store', $a), ['title' => '借書', 'body' => '那本可以借我嗎'])->assertSessionHasNoErrors();
        $second = Note::latest('id')->first();
        $this->assertSame($second->id, $second->thread_id);
        $this->assertNotSame($root->id, $second->thread_id);
    }

    public function test_new_note_always_needs_a_title_and_reply_does_not(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '第一個主題', 'body' => 'x']);
        $root = Note::sole();

        // 兩人已經有往來了，沒帶 thread 的還是新紙條 → 標題必填
        $this->actingAs($b)->post(route('notes.store', $a), ['body' => '沒有標題'])->assertSessionHasErrors(['title' => '新紙條請寫個標題。']);
        $this->assertSame(1, Note::count());
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => ''])->assertSessionHasErrors('body');
        $this->assertSame(1, Note::count());
    }

    public function test_list_shows_one_row_per_topic(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊，幾點']);
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '我可以帶點心']);
        $this->actingAs($b)->post(route('notes.store', $a), ['title' => '借書', 'body' => '那本可以借我嗎']);

        $html = $this->actingAs($a)->get('/notes')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'name="threads[]"'), '四張紙條、兩個主題 → 兩列');
        $this->assertStringContainsString('<span class="letter-replies">回覆 2</span>', $html);
        $this->assertStringContainsString('您有 <span class="threads-count">3</span> 封新紙條未讀', $html);
        $this->assertStringContainsString('我可以帶點心', $html, '摘要是這個主題最新的一張');
        $this->assertStringNotContainsString('Re: 週末聚會', $html, '回覆不會自己變成一列');
    }

    public function test_topic_page_shows_only_this_topic_and_marks_only_it_read(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊，幾點']);
        $this->actingAs($b)->post(route('notes.store', $a), ['title' => '借書', 'body' => '那本可以借我嗎']);
        $other = Note::latest('id')->first();

        $html = $this->actingAs($a)->get(route('notes.thread', $root))->assertOk()->getContent();
        $main = substr($html, strpos($html, 'class="notes-thread"'));
        $this->assertStringContainsString('<h2 id="thread-title" class="thread-topic">週末聚會</h2>', $main);
        $this->assertStringContainsString('好啊，幾點', $main);
        $this->assertStringNotContainsString('那本可以借我嗎', $main, '別的主題不混進來');
        $this->assertSame(1, substr_count($main, 'note-root'));
        $this->assertSame(1, substr_count($main, 'note-reply'));
        $this->assertStringContainsString('<input type="hidden" name="thread" value="' . $root->id . '">', $main);
        $this->assertStringNotContainsString('name="title"', $main, '回覆沒有標題欄');
        $this->assertNotNull(Note::where('thread_id', $root->id)->where('recipient_id', $a->id)->sole()->read_at);
        $this->assertNull($other->fresh()->read_at, '沒打開的主題還是未讀');

        // 帶回覆那一張的 id 也會回到它的主題
        $replyId = Note::where('thread_id', $root->id)->max('id');
        $this->actingAs($a)->get(route('notes.thread', $replyId))->assertOk()->assertSee('週末聚會');
    }

    public function test_person_page_lists_topics_and_has_new_note_form(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊']);

        $html = $this->actingAs($a)->get(route('notes.show', $b))->assertOk()->getContent();
        $main = substr($html, strpos($html, 'class="notes-thread"'));
        $this->assertStringContainsString(route('notes.thread', $root), $main);
        $this->assertStringContainsString('我 開的主題・回覆 1 則', $main);
        $this->assertMatchesRegularExpression('/<input id="title"[^>]*\srequired\b/', $main);
        $this->assertStringNotContainsString('name="thread"', $main, '這一頁寫的是新主題');
        $this->assertNull(Note::latest('id')->first()->read_at, '只看主題清單不算讀過');
    }

    public function test_cannot_see_or_reply_to_other_peoples_topic(): void
    {
        [$a, $b] = $this->pair();
        $c = $this->member('丙');
        $this->befriend($a, $c);
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '甲乙的事', 'body' => '只有我們知道']);
        $root = Note::sole();

        $this->actingAs($c)->get(route('notes.thread', $root))->assertNotFound();
        // 丙拿甲乙的主題 id，想把回覆塞進去（寄給甲）→ 404，沒有新增
        $this->actingAs($c)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '混進來'])->assertNotFound();
        // 帶的是回覆（不是主題）的 id 也不行
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好']);
        $replyId = Note::max('id');
        $this->actingAs($a)->post(route('notes.store', $b), ['thread' => $replyId, 'body' => '掛在回覆下面'])->assertNotFound();
        $this->assertSame(2, Note::count());
    }

    public function test_delete_topic_hides_whole_thread_on_my_side_only(): void
    {
        [$a, $b] = $this->pair();
        $this->actingAs($a)->post(route('notes.store', $b), ['title' => '週末聚會', 'body' => '要一起去嗎？']);
        $root = Note::sole();
        $this->actingAs($b)->post(route('notes.store', $a), ['thread' => $root->id, 'body' => '好啊']);
        $this->actingAs($b)->post(route('notes.store', $a), ['title' => '借書', 'body' => '那本可以借我嗎']);

        $this->actingAs($a)->post(route('notes.destroy'), ['threads' => [$root->id]])->assertRedirect('/notes')
            ->assertSessionHas('status', '刪掉了 2 張紙條。');
        $mine = $this->actingAs($a)->get('/notes')->getContent();
        $this->assertSame(1, substr_count($mine, 'name="threads[]"'));
        $this->assertStringNotContainsString('週末聚會', $mine);
        $this->actingAs($a)->get(route('notes.thread', $root))->assertNotFound();
        // 乙那邊還在
        $this->actingAs($b)->get(route('notes.thread', $root))->assertOk()->assertSee('要一起去嗎？');
    }

    // 編號一樣但不是同一對人的回覆（資料配錯）：不能掛到別人的主題下，自己當主題；別人的清單也不會露出那個主題（小布 2026-12-02 複測）
    public function test_legacy_reply_from_another_pair_does_not_join_the_thread(): void
    {
        [$a, $b] = $this->pair();
        $c = $this->member('丙');
        $d = $this->member('丁');
        $at = now()->subYear();
        $row = fn (string $src, int $lid, User $from, User $to, string $body) => ['legacy_source' => $src, 'legacy_id' => $lid,
            'sender_id' => $from->id, 'recipient_id' => $to->id, 'body' => $body, 'read_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        DB::table('notes')->insert([
            $row('guestbook', 601, $a, $b, '甲乙的祕密留言'),
            $row('guestbook_reply', 601, $c, $d, '丙丁的回覆（編號撞到）'),
        ]);
        Note::assignLegacyThreads();

        $g = Note::where('legacy_source', 'guestbook')->sole();
        $r = Note::where('legacy_source', 'guestbook_reply')->sole();
        $this->assertSame($r->id, $r->thread_id, '不是同一對人：自己當主題');
        $this->assertSame(1, Note::where('thread_id', $g->id)->count());
        $this->actingAs($c)->get('/notes')->assertOk()->assertDontSee('甲乙的祕密留言')->assertSee('丙丁的回覆');
        $this->actingAs($c)->get(route('notes.thread', $g))->assertNotFound();
    }

    // 舊站搬來的：留言是主題，同一個 legacy_id 的回覆掛在它下面；沒有留言的回覆自己當主題
    public function test_legacy_guestbook_pairs_become_threads(): void
    {
        [$a, $b] = $this->pair();
        $at = now()->subYear();
        $row = fn (string $src, int $lid, User $from, User $to, string $body) => ['legacy_source' => $src, 'legacy_id' => $lid,
            'sender_id' => $from->id, 'recipient_id' => $to->id, 'body' => $body, 'read_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        DB::table('notes')->insert([
            $row('guestbook', 501, $a, $b, '舊站留言一'),
            $row('guestbook_reply', 501, $b, $a, '舊站回覆一'),
            $row('guestbook', 502, $a, $b, '舊站留言二（沒人回）'),
            $row('guestbook_reply', 777, $b, $a, '留言本身是空的、只剩回覆'),
        ]);
        $this->assertSame(4, Note::whereNull('thread_id')->count());

        Note::assignLegacyThreads();
        Note::assignLegacyThreads(); // 重跑不會變

        $g1 = Note::where('legacy_source', 'guestbook')->where('legacy_id', 501)->sole();
        $this->assertSame($g1->id, $g1->thread_id);
        $this->assertSame($g1->id, Note::where('legacy_source', 'guestbook_reply')->where('legacy_id', 501)->sole()->thread_id);
        $g2 = Note::where('legacy_id', 502)->sole();
        $this->assertSame($g2->id, $g2->thread_id);
        $orphan = Note::where('legacy_id', 777)->sole();
        $this->assertSame($orphan->id, $orphan->thread_id);

        $html = $this->actingAs($a)->get('/notes')->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'name="threads[]"'));
        $main = $this->actingAs($a)->get(route('notes.thread', $g1))->assertOk()->getContent();
        $main = substr($main, strpos($main, 'class="notes-thread"'));
        $this->assertStringContainsString('舊站留言一', $main);
        $this->assertStringContainsString('舊站回覆一', $main);
        $this->assertStringNotContainsString('舊站留言二', $main);
    }

    // 2027-01-01 開站當天：對方手機認證過期，以前的紙條清單列得出來、點進去 404
    public function test_old_notes_stay_readable_when_the_other_side_cannot_receive_yet(): void
    {
        $cases = [
            '手機過期' => ['phone_verified_at' => now()->subYears(3)],
            '手機沒認證' => ['phone_verified_at' => null],
            'email 沒驗證' => ['email_verified_at' => null],
            '還沒開通' => ['profile_completed_at' => null],
            '認證都完整、沒有個人檔案' => null,
        ];
        foreach ($cases as $why => $state) {
            [$me, $other] = $this->pair();
            $root = Note::forceCreate(['sender_id' => $other->id, 'recipient_id' => $me->id, 'title' => '舊紙條', 'body' => '以前寫的內容']);
            $root->forceFill(['thread_id' => $root->id])->save();
            $state === null ? $other->profile()->delete() : $other->forceFill($state)->save();

            foreach ([route('notes.thread', $root), route('notes.show', $other)] as $url) {
                $html = $this->actingAs($me)->get($url)->assertOk()->assertSee('這位會員目前還不能收紙條，這裡只能看以前的紙條，不能再寄')->getContent();
                foreach (['這位會員還沒', '認證過期', '沒有個人檔案'] as $leak) {
                    $this->assertStringNotContainsString($leak, $html, $why . '：提示不說是哪個原因');
                }
                $this->assertStringNotContainsString('name="body"', $html, $why . '：不能再寄');
            }
            $this->actingAs($me)->get(route('notes.thread', $root))->assertSee('以前寫的內容');
            $before = Note::count();
            $this->actingAs($me)->post(route('notes.store', $other), ['title' => '新的', 'body' => '內容'])->assertNotFound();
            $this->assertSame($before, Note::count(), $why . '：直接送 POST 也不會寄出');

            // 第三個人照樣看不到
            $this->actingAs($this->member('路人'))->get(route('notes.thread', $root))->assertNotFound();

            // 對方封鎖我：照舊 404
            DB::table('blocks')->insert(['blocker_id' => $other->id, 'blocked_id' => $me->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->actingAs($me->fresh())->get(route('notes.thread', $root))->assertNotFound();
        }
    }

    public function test_unverified_member_without_old_notes_is_still_not_found(): void
    {
        [$me, $other] = $this->pair();
        $other->forceFill(['phone_verified_at' => null])->save();
        $this->actingAs($me)->get(route('notes.show', $other))->assertNotFound();
    }
}
