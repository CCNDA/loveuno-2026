<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use App\Support\Points;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 送禮物／傳紙條送出後的小動態（Asana 1221053539718695；熊叔叔 12/1）
class SendMotionTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, int $points = 10): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        if ($points > 0) {
            Points::award($u, 'test', 'seed', $points, '測試用');
        }

        return $u;
    }

    public function test_gift_sent_lands_on_profile_with_gift_motion(): void
    {
        $me = $this->member('我');
        $you = $this->member('你');
        $this->followingRedirects()->actingAs($me)
            ->post("/members/{$you->id}/gift", ['step' => 'send', 'item' => 11, 'message' => '願主祝福你'])
            ->assertOk()
            ->assertSee('<p class="notice notice-sent" role="status">', false)
            ->assertSee('data-sent-motion="gift" aria-hidden="true"', false)
            ->assertSee('禮物送給 你 了。');

        // 只在送出那一次：重新整理就沒有了
        $this->actingAs($me)->get("/members/{$you->id}")->assertDontSee('data-sent-motion', false);
        // 一般的通知（例如沒送成功、別的動作）不帶動態
        $this->followingRedirects()->actingAs($me)
            ->post("/members/{$you->id}/gift", ['step' => 'edit', 'item' => 11, 'message' => 'x'])
            ->assertDontSee('data-sent-motion', false);
    }

    public function test_note_sent_marks_only_the_new_note(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $this->befriend($a, $b);

        $this->followingRedirects()->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '第一張'])
            ->assertOk()->assertSee('紙條送出了。')
            ->assertSee('data-sent-motion="note"', false);
        $first = Note::firstOrFail();

        $res = $this->followingRedirects()->actingAs($a)->post("/notes/{$b->id}", ['body' => '第二張', 'thread' => $first->id]);
        $res->assertOk()->assertSee('回覆送出了。');
        $second = Note::latest('id')->firstOrFail();
        $this->assertNotSame($first->id, $second->id);
        $html = $res->getContent();
        $this->assertSame(1, substr_count($html, 'note-just-sent'));
        $this->assertSame(1, substr_count($html, 'data-sent-motion="note"'));
        $this->assertMatchesRegularExpression('/note-just-sent" id="note-' . $second->id . '"/', $html);

        // 對方打開、自己重新整理：都沒有
        $this->actingAs($b)->get(route('notes.thread', $first))->assertDontSee('note-just-sent', false);
        $this->actingAs($a)->get(route('notes.thread', $first))->assertDontSee('note-just-sent', false);
    }

    public function test_css_motion_is_short_and_off_for_reduced_motion(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $start = strpos($css, '/* 送出後的小動態');
        $this->assertNotFalse($start);
        $block = substr($css, $start);
        // 動畫只在「沒要求減少動態」時才掛上；要求減少時明確關掉
        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference) {' . "\n" . '    .sent-motion-gift svg { animation:', $block);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{\s*\.sent-motion svg, \.sent-motion \.sm-lid, \.sent-motion \.sm-spark, \.note-paper \.note-just-sent, \.note-paper \.note-just-sent \.sent-motion-note \{ animation: none !important; \}/', $block);
        // 不吃滑鼠
        $this->assertStringContainsString('pointer-events: none', $block);
        // 每段「時長＋延遲」都 ≤ 1 秒
        preg_match_all('/animation: sm-[a-z-]+ ([.\d]+)s [^;]*?(?: ([.\d]+)s)? both;/', $block, $m, PREG_SET_ORDER);
        $this->assertGreaterThanOrEqual(4, count($m));
        foreach ($m as $hit) {
            $this->assertLessThanOrEqual(1.0, (float) $hit[1] + (float) ($hit[2] ?? 0), $hit[0]);
        }
        preg_match_all('/sm-spark-\d \{ animation-delay: ([.\d]+)s; \}/', $block, $d);
        $this->assertCount(3, $d[1]);
        foreach ($d[1] as $delay) {
            $this->assertLessThanOrEqual(1.0, 0.45 + (float) $delay); // 星星本身 .45s
        }
        // 顏色只用變數：這段沒有色碼
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,6}\b|rgba?\(/', $block);
    }
}
