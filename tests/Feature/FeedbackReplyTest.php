<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\FeedbackReplied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 後台回覆回報（熊叔叔 2026-12-23 TG 三題都選甲）：
// ① 特權帳號＝所有管理員 ② 沒登入但留 Email 的用 Email 回 ③ 會員回覆管理員的紙條不用先互送禮物
class FeedbackReplyTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, array $attrs = []): User
    {
        $u = User::factory()->create(['name' => $name] + $attrs);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function feedback(array $attrs): Feedback
    {
        $f = new Feedback(['kind' => 'problem', 'body' => '日記存不起來']);
        $f->forceFill($attrs)->save();

        return $f->fresh();
    }

    public function test_admin_replies_to_member_by_note_and_member_can_reply_without_gifts(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $m = $this->member('會員甲');
        $f = $this->feedback(['user_id' => $m->id]);

        $this->actingAs($admin)->get(route('admin.feedback'))->assertOk()->assertSee('用您的帳號寄紙條給這位會員', false);
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => "謝謝回報\n已經修好了"])
            ->assertSessionHas('status', "第 {$f->id} 則已經用紙條回覆了。");

        $note = Note::sole();
        $this->assertSame([$admin->id, $m->id], [$note->sender_id, $note->recipient_id]);
        $this->assertSame("回覆您的回報（第 {$f->id} 則）", $note->title);
        $f->refresh();
        $this->assertSame(['note', $admin->id, 'doing'], [$f->replied_via, $f->replied_by, $f->status]);
        $this->assertSame("謝謝回報\n已經修好了", $f->reply_body);
        $this->actingAs($admin)->get(route('admin.feedback'))->assertSee('用紙條回覆了')->assertSee('再回覆一次');

        // 會員沒跟管理員互送禮物，也能在這個主題直接回
        $this->actingAs($m)->get(route('notes.thread', $note))->assertOk()->assertSee('name="body"', false);
        $this->actingAs($m)->post("/notes/{$admin->id}", ['thread' => $note->id, 'body' => '謝謝！'])->assertSessionHas('status', '回覆送出了。');
        $this->assertSame(2, Note::count());
    }

    public function test_member_cannot_start_notes_to_admin_who_never_wrote(): void
    {
        $admin = $this->member('別的管理員', ['is_admin' => true]);
        $m = $this->member('會員乙');

        $this->actingAs($m)->post("/notes/{$admin->id}", ['title' => '你好', 'body' => '想認識'])->assertSessionMissing('sent_note');
        $this->assertSame(0, Note::count());
    }

    public function test_guest_with_email_gets_mail_and_guest_without_email_cannot_be_replied(): void
    {
        Notification::fake();
        $admin = $this->member('小編', ['is_admin' => true]);
        $f = $this->feedback(['email' => 'guest@example.com']);

        $this->actingAs($admin)->get(route('admin.feedback'))->assertSee('寄 Email 到 guest@example.com');
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => '請清一下快取再試'])
            ->assertSessionHas('status', "第 {$f->id} 則已經用Email回覆了。");
        Notification::assertSentOnDemand(FeedbackReplied::class, function (FeedbackReplied $n, array $channels, AnonymousNotifiable $to) {
            $mail = $n->toMail($to);

            return $to->routes['mail'] === 'guest@example.com' && in_array('請清一下快取再試', $mail->introLines, true)
                && ! in_array('日記存不起來', $mail->introLines, true); // 不放對方原本寫的
        });
        $this->assertSame(0, Note::count());
        $this->assertSame('email', $f->fresh()->replied_via);

        $none = $this->feedback(['email' => '']);
        $this->actingAs($admin)->get(route('admin.feedback'))->assertSee('沒有登入也沒有留 Email，沒辦法回覆。');
        $this->actingAs($admin)->post(route('admin.feedback.reply', $none), ['reply' => '回不到'])
            ->assertSessionHas('status', "第 {$none->id} 則沒有登入也沒有留 Email，沒辦法回覆。");
        $this->assertNull($none->fresh()->replied_at);
        Notification::assertSentOnDemandTimes(FeedbackReplied::class, 1);
    }

    public function test_validation_and_only_admins(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $m = $this->member('會員丙');
        $f = $this->feedback(['user_id' => $m->id]);

        $this->actingAs($m)->post(route('admin.feedback.reply', $f), ['reply' => '我不是管理員'])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => ''])->assertSessionHasErrors('reply');
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => str_repeat('字', 1001)])->assertSessionHasErrors('reply');
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => ['a']])->assertSessionHasErrors('reply');
        $this->assertSame(0, Note::count());
        $this->assertNull($f->fresh()->replied_at);
    }

    public function test_mail_failure_keeps_feedback_untouched_and_input(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $f = $this->feedback(['email' => 'guest@example.com']);
        config(['mail.default' => 'no-such-mailer']); // 寄信時解析不到 mailer 會拋例外（模擬寄不出去）

        $this->actingAs($admin)->from(route('admin.feedback'))
            ->post(route('admin.feedback.reply', $f), ['reply' => '先打好的回覆', 'reply_for' => $f->id])
            ->assertRedirect(route('admin.feedback'))
            ->assertSessionHas('status', "第 {$f->id} 則的回覆信寄不出去，請稍後再試。");
        $f->refresh();
        $this->assertNull($f->replied_at);
        $this->assertNull($f->reply_body);
        $this->assertSame('open', $f->status);
        // 跳回來剛打的字還在，只填回原本那一則
        $this->actingAs($admin)->withSession(['_old_input' => ['reply' => '先打好的回覆', 'reply_for' => (string) $f->id]])
            ->get(route('admin.feedback'))->assertSee('>先打好的回覆</textarea>', false);
    }

    public function test_deleted_member_notes_stay_read_only_not_404(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $m = $this->member('會員戊');
        $f = $this->feedback(['user_id' => $m->id]);
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => '你好']);
        $note = Note::sole();

        $m->forceFill(['deleted_at' => now()])->save();
        $this->actingAs($admin)->get(route('notes.thread', $note))->assertOk()->assertSee('你好')->assertDontSee('name="body"', false);
        $this->actingAs($admin)->get("/notes/{$m->id}")->assertOk()->assertDontSee('name="body"', false);
        $this->actingAs($admin)->post("/notes/{$m->id}", ['thread' => $note->id, 'body' => '還在嗎'])->assertNotFound();
        $this->assertSame(1, Note::count());
    }

    public function test_admin_own_feedback_is_not_replied(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $f = $this->feedback(['user_id' => $admin->id]);
        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => '自己回自己'])
            ->assertSessionHas('status', "第 {$f->id} 則是您自己送的回報，不用回覆。");
        $this->assertSame(0, Note::count());
    }

    public function test_blocked_member_is_not_sent(): void
    {
        $admin = $this->member('小編', ['is_admin' => true]);
        $m = $this->member('會員丁');
        $f = $this->feedback(['user_id' => $m->id]);
        DB::table("blocks")->insert(["blocker_id" => $m->id, "blocked_id" => $admin->id, "created_at" => now(), "updated_at" => now()]);

        $this->actingAs($admin)->post(route('admin.feedback.reply', $f), ['reply' => '你好'])
            ->assertSessionHas('status', "第 {$f->id} 則的會員現在收不到紙條（封鎖或已註銷），沒有寄出。");
        $this->assertSame(0, Note::count());
    }

    // 小布 12/23 審查 PR #38 順手補：連按兩下、或別的管理員開舊頁面，不會再送一次、也不蓋掉紀錄
    public function test_double_or_stale_reply_is_refused_and_record_kept(): void
    {
        $a = $this->member('小編', ['is_admin' => true]);
        $b = $this->member('小幫手', ['is_admin' => true]);
        $m = $this->member('會員己');
        $f = $this->feedback(['user_id' => $m->id]);

        $this->actingAs($a)->post(route('admin.feedback.reply', $f), ['reply' => 'first', 'seen' => ''])
            ->assertSessionHas('status', "第 {$f->id} 則已經用紙條回覆了。");
        $first = $f->fresh();

        // B 開頁時還沒人回（seen 是空的）；A 自己連按（不同內容也一樣擋）
        $this->actingAs($b)->post(route('admin.feedback.reply', $f), ['reply' => 'second', 'seen' => ''])
            ->assertSessionHas('status', sprintf('第 %d 則在您打開這頁之後，小編 已經在 %s 回覆了，這次沒有送出；請看過再決定要不要再回覆一次。', $f->id, $first->replied_at->shown()->format('Y/n/j H:i')));
        $this->actingAs($a)->post(route('admin.feedback.reply', $f), ['reply' => 'first again']);

        $this->assertSame(1, Note::count());
        $f->refresh();
        $this->assertSame(['first', $a->id], [$f->reply_body, $f->replied_by]);
        $this->assertEquals($first->replied_at, $f->replied_at);
    }

    public function test_deliberate_second_reply_still_works_and_mail_failure_restores_previous(): void
    {
        $a = $this->member('小編', ['is_admin' => true]);
        $b = $this->member('小幫手', ['is_admin' => true]);
        $m = $this->member('會員庚');
        $f = $this->feedback(['user_id' => $m->id]);
        $this->actingAs($a)->post(route('admin.feedback.reply', $f), ['reply' => '先回一次']);

        // 重新整理過、看得到上一次回覆的頁面：表單帶著那次的時間，可以再回覆一次
        $this->travel(5)->minutes();
        $page = $this->actingAs($b)->get(route('admin.feedback'))->assertSee('再回覆一次');
        $seen = $f->fresh()->getRawOriginal('replied_at');
        $page->assertSee('name="seen" value="' . $seen . '"', false);
        $this->actingAs($b)->post(route('admin.feedback.reply', $f), ['reply' => '補充一下', 'seen' => $seen])
            ->assertSessionHas('status', "第 {$f->id} 則已經用紙條回覆了。");
        $this->assertSame(2, Note::count());
        $this->assertSame(['補充一下', $b->id], [$f->fresh()->reply_body, $f->fresh()->replied_by]);

        // Email 回覆寄不出去：放掉，還原成上一次的回覆
        $g = $this->feedback(['email' => 'guest@example.com']);
        $this->actingAs($a)->post(route('admin.feedback.reply', $g), ['reply' => 'mail one']);
        $before = $g->fresh();
        $this->travel(5)->minutes();
        config(['mail.default' => 'no-such-mailer']);
        $this->actingAs($b)->post(route('admin.feedback.reply', $g), ['reply' => 'mail two', 'seen' => $before->getRawOriginal('replied_at')])
            ->assertSessionHas('status', "第 {$g->id} 則的回覆信寄不出去，請稍後再試。");
        $g->refresh();
        $this->assertSame(['mail one', $a->id], [$g->reply_body, $g->replied_by]);
        $this->assertSame($before->getRawOriginal('replied_at'), $g->getRawOriginal('replied_at'));
    }
}
