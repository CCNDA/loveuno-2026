<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryAmenNotice;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\NewActivity;
use App\Support\DiaryNotify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 日記被按阿們、被留言要通知作者（熊叔叔 2026-12-01；12/2 甲「要（照舊站，可以在設定關掉）」；Asana 1221054475708807）
class DiaryNotifyAuthorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); // 不寄真的信
    }

    private function member(string $name, array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author, array $over = []): Diary
    {
        return $author->diaries()->create($over + [
            'title' => '感恩的一天', 'body' => '內容', 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
    }

    private function amen(User $who, Diary $d, string $want = 'on')
    {
        return $this->actingAs($who)->post("/diaries/{$d->id}/pray", ['want' => $want, 'from' => 'show']);
    }

    private function bell(User $me): string
    {
        return $this->actingAs($me)->get('/')->getContent();
    }

    public function test_amen_notifies_author_by_bell_and_email(): void
    {
        $author = $this->member('作者');
        $v = $this->member('讀者甲');
        $d = $this->diary($author);

        $this->amen($v, $d)->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 1);
        Notification::assertSentTo($author, NewActivity::class, function ($n) use ($author) {
            $mail = json_encode($n->toMail($author)->toArray(), JSON_UNESCAPED_UNICODE);

            return str_contains($mail, '心情日記的新「阿們」') && ! str_contains($mail, '讀者甲') && ! str_contains($mail, '感恩的一天');
        });
        $this->assertStringContainsString('讀者甲 為你的日記〈感恩的一天〉說阿們。', $this->bell($author));
    }

    public function test_prayer_diary_wording(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author, ['is_prayer' => true, 'title' => '請為面試禱告']);
        $this->amen($this->member('禱告的人'), $d);
        Notification::assertSentTo($author, NewActivity::class, fn ($n) => str_contains(json_encode($n->toMail($author)->toArray(), JSON_UNESCAPED_UNICODE), '代禱事項的新「為你禱告」'));
        $this->assertStringContainsString('禱告的人 為你的代禱事項〈請為面試禱告〉禱告。', $this->bell($author));
    }

    public function test_comment_notifies_author_by_email_and_bell(): void
    {
        $author = $this->member('作者');
        $f = $this->member('朋友乙');
        $this->befriend($author, $f);
        $d = $this->diary($author);

        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '加油！這是秘密內容'])->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 1);
        Notification::assertSentTo($author, NewActivity::class, function ($n) use ($author) {
            $mail = json_encode($n->toMail($author)->toArray(), JSON_UNESCAPED_UNICODE);

            return str_contains($mail, '一則心情日記的新留言') && ! str_contains($mail, '秘密內容') && ! str_contains($mail, '朋友乙');
        });
        $this->assertStringContainsString('朋友乙 回應了你的日記〈感恩的一天〉。', $this->bell($author));
    }

    public function test_own_diary_never_notifies(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $this->amen($author, $d)->assertForbidden();
        $this->actingAs($author)->post("/diaries/{$d->id}/comments", ['body' => '自己補一句'])->assertRedirect();
        // 直接呼叫也擋（萬一以後別的地方呼叫）
        DiaryNotify::amen($d, $author);
        DiaryNotify::comment($d, $author);
        Notification::assertNothingSent();
        $this->assertSame(0, DiaryAmenNotice::count());
    }

    public function test_un_amen_sends_nothing_and_re_amen_is_not_notified_again(): void
    {
        $author = $this->member('作者');
        $v = $this->member('讀者');
        $d = $this->diary($author);

        $this->amen($v, $d);
        Notification::assertSentToTimes($author, NewActivity::class, 1);
        $this->amen($v, $d, 'off');
        $this->assertSame(0, $d->prayers()->count());
        Notification::assertSentToTimes($author, NewActivity::class, 1);
        $this->assertSame(1, DiaryAmenNotice::count()); // 先前那則通知留著

        $this->travel(2)->hours();
        $this->amen($v, $d); // 同一個人再按：不再通知
        Notification::assertSentToTimes($author, NewActivity::class, 1);
        $this->assertSame(1, DiaryAmenNotice::count());
    }

    public function test_blocked_either_way_sends_nothing(): void
    {
        $author = $this->member('作者');
        $a = $this->member('被作者封鎖');
        $b = $this->member('封鎖了作者');
        $this->befriend($author, $a, $b);
        $d = $this->diary($author);
        DB::table('blocks')->insert([
            ['blocker_id' => $author->id, 'blocked_id' => $a->id, 'created_at' => now(), 'updated_at' => now()],
            ['blocker_id' => $b->id, 'blocked_id' => $author->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        foreach ([$a, $b] as $u) {
            $this->amen($u, $d)->assertNotFound();
            $this->actingAs($u)->post("/diaries/{$d->id}/comments", ['body' => 'x'])->assertNotFound();
            DiaryNotify::amen($d, $u); // 直接呼叫也擋
            DiaryNotify::comment($d, $u);
        }
        Notification::assertNothingSent();
        $this->assertSame(0, DiaryAmenNotice::count());
    }

    public function test_block_after_amen_hides_actor_from_bell(): void
    {
        $author = $this->member('作者');
        $v = $this->member('後來被封鎖');
        $d = $this->diary($author);
        $this->amen($v, $d);
        $this->assertStringContainsString('後來被封鎖 為你的日記', $this->bell($author));
        DB::table('blocks')->insert(['blocker_id' => $author->id, 'blocked_id' => $v->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringNotContainsString('後來被封鎖', $this->bell($author));
    }

    public function test_amens_within_window_are_merged(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $u1 = $this->member('第一位');
        $u2 = $this->member('第二位');
        $u3 = $this->member('第三位');
        $u4 = $this->member('第四位');

        $this->amen($u1, $d);
        $this->travel(10)->minutes();
        $this->amen($u2, $d);
        $this->travel(15)->minutes(); // 距第一個人 25 分鐘，還在 30 分鐘內
        $this->amen($u3, $d);
        Notification::assertSentToTimes($author, NewActivity::class, 1); // 只寄第一封
        $this->assertSame(1, DiaryAmenNotice::count());
        $html = $this->bell($author);
        $this->assertStringContainsString('第三位 等 3 人 為你的日記〈感恩的一天〉說阿們。', $html);
        $this->assertStringNotContainsString('第一位 為你的日記', $html);

        $this->travel(10)->minutes(); // 距第一個人 35 分鐘：另起一則
        $this->amen($u4, $d);
        Notification::assertSentToTimes($author, NewActivity::class, 2);
        $this->assertSame(2, DiaryAmenNotice::count());
        $this->assertStringContainsString('第四位 為你的日記〈感恩的一天〉說阿們。', $this->bell($author));

        // 別篇日記不併
        $d2 = $this->diary($author, ['title' => '另一篇']);
        $this->amen($u1, $d2);
        Notification::assertSentToTimes($author, NewActivity::class, 3);
    }

    public function test_email_off_means_bell_only(): void
    {
        $author = $this->member('作者', ['notify_email' => false]);
        $f = $this->member('朋友');
        $this->befriend($author, $f);
        $d = $this->diary($author);

        $this->amen($f, $d);
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '加油'])->assertRedirect();
        Notification::assertNothingSent();
        $html = $this->bell($author);
        $this->assertStringContainsString('朋友 為你的日記〈感恩的一天〉說阿們。', $html);
        $this->assertStringContainsString('朋友 回應了你的日記〈感恩的一天〉。', $html);
    }

    // 熊叔叔 12/12「甲 留言也 30 分鐘併一封」：同一篇 30 分鐘內的留言只寄第一封，過了再寄；別篇各自算；通知鈴每則都列
    public function test_comments_on_same_diary_merge_into_one_email_per_30_minutes(): void
    {
        $author = $this->member('作者');
        $f = $this->member('朋友甲');
        $g = $this->member('朋友乙');
        $this->befriend($author, $f);
        $this->befriend($author, $g);
        $d = $this->diary($author);
        $d2 = $this->diary($author, ['title' => '第二篇']);

        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '第一則'])->assertRedirect();
        $this->actingAs($g)->post("/diaries/{$d->id}/comments", ['body' => '第二則'])->assertRedirect();
        $this->travel(29)->minutes();
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '第三則'])->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 1);

        $this->actingAs($g)->post("/diaries/{$d2->id}/comments", ['body' => '別篇'])->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 2);

        $this->travel(2)->minutes(); // 第一封寄出後 31 分鐘：同一篇再寄
        $this->actingAs($g)->post("/diaries/{$d->id}/comments", ['body' => '第四則'])->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 3);

        $html = $this->bell($author);
        $this->assertStringContainsString('朋友甲 回應了你的日記〈感恩的一天〉。', $html);
        $this->assertStringContainsString('朋友乙 回應了你的日記〈感恩的一天〉。', $html);
    }

    public function test_email_off_does_not_use_up_the_comment_window(): void
    {
        $author = $this->member('作者', ['notify_email' => false]);
        $f = $this->member('朋友');
        $this->befriend($author, $f);
        $d = $this->diary($author);
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '關著的時候'])->assertRedirect();
        $author->forceFill(['notify_email' => true])->save();
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '打開之後'])->assertRedirect();
        Notification::assertSentToTimes($author, NewActivity::class, 1);
    }

    // 小布 12/12 審查建議 1：通知那段出錯只記錄，按阿們、留言本身照常成功（不用 DDL 造錯：DROP 會隱式 COMMIT、弄壞測試交易）
    public function test_notify_failure_does_not_break_amen_or_comment(): void
    {
        $author = $this->member('作者');
        $f = $this->member('朋友');
        $this->befriend($author, $f);
        $d = $this->diary($author);
        \Illuminate\Support\Facades\Exceptions::fake();
        DiaryAmenNotice::creating(fn () => throw new \RuntimeException('通知壞掉（阿們）'));

        $this->amen($f, $d)->assertRedirect();
        $this->assertSame(1, DB::table('diary_prayers')->where('diary_id', $d->id)->where('user_id', $f->id)->count());
        \Illuminate\Support\Facades\Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === '通知壞掉（阿們）');

        Notification::shouldReceive('send')->andThrow(new \RuntimeException('通知壞掉（留言）')); // 寄信那一步壞掉
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '照樣留得了'])->assertRedirect();
        $this->assertSame(1, DiaryComment::where('diary_id', $d->id)->count());
        \Illuminate\Support\Facades\Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === '通知壞掉（留言）');
    }

    public function test_deleted_comment_keeps_sent_email(): void
    {
        $author = $this->member('作者');
        $f = $this->member('朋友');
        $this->befriend($author, $f);
        $d = $this->diary($author);
        $this->actingAs($f)->post("/diaries/{$d->id}/comments", ['body' => '要刪的留言']);
        $c = DiaryComment::firstOrFail();
        $this->actingAs($f)->delete("/diaries/{$d->id}/comments/{$c->id}")->assertRedirect();
        $this->assertSame(0, DiaryComment::count());
        Notification::assertSentToTimes($author, NewActivity::class, 1); // 已寄的信收不回；刪留言也不再寄
    }
}
