<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\ContactReplied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// D-07 後台回信給會員（熊叔叔 2026-12-12 TG 選甲；Asana 1221669052500519）：
// 從「聯絡我們的來信」直接回信；從愛諾園寄出、Reply-To 是愛諾園信箱，不露管理員自己的信箱；後台留紀錄。
class ContactReplyTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['name' => '小編', 'email' => 'editor-private@example.org', 'is_admin' => true]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function message(array $attrs = []): ContactMessage
    {
        $m = new ContactMessage(['name' => '王小明', 'email' => 'asker@example.com', 'subject' => 'service', 'body' => '請問怎麼改暱稱？我找不到地方']);
        $m->forceFill($attrs)->save();

        return $m->fresh();
    }

    public function test_admin_replies_by_mail_from_loveuno_and_record_is_kept(): void
    {
        Notification::fake();
        config(['loveuno.contact_email' => 'support@loveuno.com']);
        $admin = $this->admin();
        $m = $this->message();

        $this->actingAs($admin)->get(route('admin.contacts'))->assertOk()->assertSee('回信（寄 Email 到 asker@example.com）');
        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => "您好\n在「帳號設定」最上面就可以改"])
            ->assertRedirect(route('admin.contacts'))
            ->assertSessionHas('status', "第 {$m->id} 封已經回信到 asker@example.com 了。");

        Notification::assertSentOnDemand(ContactReplied::class, function (ContactReplied $n, array $channels, AnonymousNotifiable $to) use ($m) {
            $mail = $n->toMail($to);

            return $to->routes['mail'] === 'asker@example.com'
                && $mail->subject === "回覆您的來信（第 {$m->id} 封）｜愛諾園"
                && in_array('在「帳號設定」最上面就可以改', $mail->introLines, true)
                && ! in_array('請問怎麼改暱稱？我找不到地方', $mail->introLines, true) // 不放對方原本寫的
                && $mail->replyTo === [['support@loveuno.com', '愛諾園']]
                && ! str_contains(json_encode($mail->toArray() + ['r' => $mail->replyTo, 'f' => $mail->from], JSON_UNESCAPED_UNICODE), 'editor-private@example.org'); // 不露管理員信箱
        });
        Notification::assertSentOnDemandTimes(ContactReplied::class, 1);

        $m->refresh();
        $this->assertSame("您好\n在「帳號設定」最上面就可以改", $m->reply_body);
        $this->assertSame($admin->id, $m->replied_by);
        $this->assertNotNull($m->replied_at);
        $this->assertNotNull($m->handled_at); // 回了信就算處理過了
        $this->actingAs($admin)->get(route('admin.contacts'))->assertSee('小編 在')->assertSee('回信了：')->assertSee('在「帳號設定」最上面就可以改');
    }

    public function test_validation_and_only_admins(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $member = User::factory()->create(['name' => '一般會員']);
        Profile::create(['user_id' => $member->id, 'gender' => '男']);
        $m = $this->message();

        $this->post(route('admin.contacts.reply', $m), ['reply' => '沒登入'])->assertRedirect();
        $this->actingAs($member)->post(route('admin.contacts.reply', $m), ['reply' => '我不是管理員'])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => ''])->assertSessionHasErrors('reply');
        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => '   '])->assertSessionHasErrors('reply');
        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => str_repeat('字', 1001)])->assertSessionHasErrors('reply');
        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => ['a']])->assertSessionHasErrors('reply');

        Notification::assertNothingSent();
        $m->refresh();
        $this->assertNull($m->replied_at);
        $this->assertNull($m->handled_at);
    }

    public function test_mail_failure_keeps_message_untouched_and_input(): void
    {
        $admin = $this->admin();
        $m = $this->message();
        config(['mail.default' => 'no-such-mailer']); // 寄信時解析不到 mailer 會拋例外（模擬寄不出去）

        $this->actingAs($admin)->from(route('admin.contacts'))
            ->post(route('admin.contacts.reply', $m), ['reply' => '先打好的回信', 'reply_for' => $m->id])
            ->assertRedirect(route('admin.contacts'))
            ->assertSessionHas('status', "第 {$m->id} 封的回信寄不出去，請稍後再試。");
        $m->refresh();
        $this->assertNull($m->replied_at);
        $this->assertNull($m->reply_body);
        $this->assertNull($m->handled_at);
        $this->actingAs($admin)->withSession(['_old_input' => ['reply' => '先打好的回信', 'reply_for' => (string) $m->id]])
            ->get(route('admin.contacts'))->assertSee('>先打好的回信</textarea>', false);
    }

    // 小布 12/23 審查：A 回 first、B 回 second、再送一次 second → 原本寄 3 封、紀錄只剩 B 的 second
    public function test_message_is_replied_only_once_and_first_record_is_kept(): void
    {
        Notification::fake();
        $a = $this->admin();
        $b = $this->admin(['name' => '小幫手', 'email' => 'helper-private@example.org']);
        $m = $this->message();

        $this->actingAs($a)->post(route('admin.contacts.reply', $m), ['reply' => 'first'])
            ->assertSessionHas('status', "第 {$m->id} 封已經回信到 asker@example.com 了。");
        $first = $m->fresh();

        // 另一位管理員開的是舊頁面，還看得到回信框
        $this->actingAs($b)->post(route('admin.contacts.reply', $m), ['reply' => 'second'])
            ->assertRedirect(route('admin.contacts'))
            ->assertSessionHas('status', sprintf('第 %d 封已經由 小編 在 %s 回過信了，這次沒有寄出。', $m->id, $first->replied_at->shown()->format('Y/n/j H:i')));
        $this->actingAs($b)->post(route('admin.contacts.reply', $m), ['reply' => 'second']);
        $this->actingAs($a)->post(route('admin.contacts.reply', $m), ['reply' => 'third']);

        Notification::assertSentOnDemandTimes(ContactReplied::class, 1);
        $m->refresh();
        $this->assertSame('first', $m->reply_body);
        $this->assertSame($a->id, $m->replied_by);
        $this->assertEquals($first->replied_at, $m->replied_at);
    }

    public function test_reply_body_is_escaped_in_admin_list(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $m = $this->message();

        $this->actingAs($admin)->post(route('admin.contacts.reply', $m), ['reply' => '<script>alert(1)</script>']);
        $this->actingAs($admin)->get(route('admin.contacts'))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }
}
