<?php

namespace Tests\Feature;

use App\Models\Friendship;
use App\Models\Meetup;
use App\Models\MeetupMessage;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\NewActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 約會留言板（熊叔叔 12/9，Asana 1221307820507553）
class MeetupMessageTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender = '女', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990]);

        return $u;
    }

    // 直接建一個約會（邀請流程 MeetupTest 測過了）
    private function meetup(User $from, User $to, array $over = []): Meetup
    {
        $m = new Meetup;
        $m->forceFill(['sender_id' => $from->id, 'recipient_id' => $to->id, 'status' => 'pending', 'meet_on' => today()->addDays(7)->toDateString(),
            'meet_time' => '10:30', 'place' => '台北靈糧堂', 'activity' => 'sunday', 'company' => 'friends', 'message' => '一起做主日吧'] + $over)->save();

        return $m;
    }

    private function pair(): array
    {
        $he = $this->member('弟兄', '男');
        $she = $this->member('姊妹');
        Friendship::raise($he, $she, 2);

        return [$he, $she, $this->meetup($he, $she)];
    }

    public function test_both_parties_post_and_see_newest_first_and_other_is_notified(): void
    {
        Notification::fake();
        $this->withoutDefer();
        [$he, $she, $m] = $this->pair();

        $this->actingAs($he)->get("/dates/{$m->id}")->assertOk()->assertSee('關於這次約會的留言')->assertSee('目前還沒有留言');
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => "  那天我會早點到\n<b>門口</b>見  "])
            ->assertRedirect(route('meetups.show', $m) . '#meetup-board')->assertSessionHas('status', '留言送出了。');
        $this->travel(1)->minutes();
        $this->actingAs($she)->post("/dates/{$m->id}/messages", ['body' => '好，門口見'])->assertRedirect();

        $this->assertSame(["那天我會早點到\n<b>門口</b>見", '好，門口見'], MeetupMessage::orderBy('id')->pluck('body')->all());
        $this->assertSame([$he->id, $she->id], MeetupMessage::orderBy('id')->pluck('user_id')->all());

        // 雙方都看得到；新的在前；內容 escape、換行變 <br>
        $this->actingAs($she)->get("/dates/{$m->id}")->assertOk()
            ->assertSeeInOrder(['好，門口見', '那天我會早點到'])
            ->assertSee('那天我會早點到<br />' . "\n" . '&lt;b&gt;門口&lt;/b&gt;見', false)
            ->assertDontSee('<b>門口</b>', false);
        $this->actingAs($he)->get("/dates/{$m->id}")->assertOk()->assertSee('好，門口見');

        // 通知對方，通知裡沒有留言內容
        Notification::assertSentTo($she, NewActivity::class, function (NewActivity $n) use ($she) {
            $mail = $n->toMail($she);

            return $mail->subject === '您有一則新的約會留言｜愛諾園' && ! str_contains(implode("\n", $mail->introLines), '門口');
        });
        Notification::assertSentTo($he, NewActivity::class);
        Notification::assertSentTimes(NewActivity::class, 2);
    }

    // 熊叔叔 12/11 TG「約會的留言也需要調整呈現方式」→ 跟紙條串一樣的紙條（Asana 1221412822373360 同批）
    public function test_board_is_paper_slips_with_signature(): void
    {
        Notification::fake();
        $this->withoutDefer();
        [$he, $she, $m] = $this->pair();
        $this->travelTo(now()->setTime(19, 12));
        $this->actingAs($he)->post(route('meetups.messages.store', $m), ['body' => '好，門口見'])->assertRedirect();
        $this->actingAs($she)->post(route('meetups.messages.store', $m), ['body' => str_repeat('那天我會早點到，先幫你占位子。', 10)])->assertRedirect();

        $html = $this->actingAs($he)->get(route('meetups.show', $m))->assertOk()->getContent();
        $this->assertStringContainsString('<ol class="note-list note-paper">', $html);
        $this->assertStringNotContainsString('class="note-head"', $html);
        $this->assertStringContainsString('今天 19:12', $html);
        $this->assertMatchesRegularExpression('/class="note note-theirs note-long"/', $html, '字多的留言要另排');
        $this->assertMatchesRegularExpression('/class="note note-mine"/', $html);
        $i = strpos($html, '好，門口見');
        $this->assertLessThan($i, strrpos(substr($html, 0, $i), 'class="note-sign"'), '署名排在內文前面');
    }

    public function test_can_post_in_any_state(): void
    {
        Notification::fake();
        [$he, $she, $m] = $this->pair();
        $m->forceFill(['status' => 'cancelled', 'closing_note' => '臨時出差'])->save();
        $this->actingAs($she)->post("/dates/{$m->id}/messages", ['body' => '下次再約'])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(10)->days(); // 約會日過了
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => '好'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $m->messages()->count());
    }

    public function test_empty_and_too_long_body_rejected(): void
    {
        Notification::fake();
        [$he, , $m] = $this->pair();
        $this->actingAs($he)->from("/dates/{$m->id}")->post("/dates/{$m->id}/messages", ['body' => '   '])
            ->assertRedirect("/dates/{$m->id}")->assertSessionHasErrorsIn('board', ['body' => '請輸入留言內容。']);
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => str_repeat('長', 1001)])->assertSessionHasErrorsIn('board', 'body');
        $this->assertSame(0, MeetupMessage::count());
        Notification::assertNothingSent();
    }

    public function test_board_errors_show_only_under_the_board_form(): void
    {
        [$he, , $m] = $this->pair();
        $this->actingAs($he)->from("/dates/{$m->id}")->followingRedirects()->post("/dates/{$m->id}/messages", ['body' => ''])
            ->assertOk()->assertSee('留言沒有送出')->assertSee('href="#board-body"', false)->assertSee('id="board-body-error"', false);
    }

    public function test_third_user_and_blocked_get_404(): void
    {
        Notification::fake();
        [$he, $she, $m] = $this->pair();
        $stranger = $this->member('路人');
        $this->actingAs($stranger)->get("/dates/{$m->id}")->assertNotFound();
        $this->actingAs($stranger)->post("/dates/{$m->id}/messages", ['body' => '我也要說'])->assertNotFound();

        DB::table('blocks')->insert(['blocker_id' => $she->id, 'blocked_id' => $he->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($he)->get("/dates/{$m->id}")->assertNotFound();
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => '還在嗎'])->assertNotFound();
        $this->actingAs($she)->post("/dates/{$m->id}/messages", ['body' => '封鎖了'])->assertNotFound(); // 封鎖的人自己也不能留
        $this->assertSame(0, MeetupMessage::count());
        Notification::assertNothingSent();
    }

    public function test_messages_paginate_and_deleting_account_removes_them(): void
    {
        [$he, $she, $m] = $this->pair();
        for ($i = 1; $i <= 21; $i++) {
            $msg = new MeetupMessage(['body' => "第{$i}則留言"]);
            $msg->meetup_id = $m->id;
            $msg->user_id = $i % 2 ? $he->id : $she->id;
            $msg->save();
        }
        $this->actingAs($she)->get("/dates/{$m->id}")->assertSee('第21則留言')->assertDontSee('第1則留言<')->assertSee('第 1 頁，共 2 頁');
        $this->actingAs($she)->get("/dates/{$m->id}?page=2")->assertSee('第1則留言')->assertDontSee('第21則留言');

        \App\Support\AccountDeleter::delete($he, '測試', $he);
        $this->assertSame(0, MeetupMessage::count()); // 約會刪掉，留言跟著刪
    }

    public function test_legacy_import_maps_skips_and_does_not_duplicate(): void
    {
        $dir = sys_get_temp_dir() . '/lu2026_datemsg_test_' . getmypid();
        @mkdir($dir, 0700, true);
        try {
            $a = User::factory()->create(['legacy_id' => 1000001]);
            $b = User::factory()->create(['legacy_id' => 1000002]);
            User::factory()->create(['legacy_id' => 1000003]); // 搬進來了，但不是約會雙方
            file_put_contents("{$dir}/content_manifest.json", '{"kinds":["date","dateguestbook"]}');
            $line = fn (array $rows) => implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) . "\n";
            file_put_contents("{$dir}/date.jsonl", $line([
                ['legacy_id' => 7, 'from' => 1000001, 'to' => 1000002, 'date' => '2019-03-03', 'time' => '9:30 AM', 'place' => '台北', 'activity' => '主日聚會', 'single' => '', 'message' => '一起去', 'at' => '2019-03-01 10:00:00', 'result' => 1, 'result_at' => '2019-03-02 10:00:00', 'result_msg' => '好'],
            ]));
            file_put_contents("{$dir}/dateguestbook.jsonl", $line([
                ['legacy_id' => 501, 'date' => 7, 'from' => 1000001, 'body' => "第一行\n<第二行>", 'at' => '2019-03-02 21:15:00'],
                ['legacy_id' => 502, 'date' => 7, 'from' => 1000002, 'body' => '收到', 'at' => '2019-03-02 22:00:00'],
                ['legacy_id' => 503, 'date' => 99, 'from' => 1000001, 'body' => '約會沒搬', 'at' => '2019-03-02 22:00:00'],
                ['legacy_id' => 504, 'date' => 7, 'from' => 1999999, 'body' => '人沒搬', 'at' => '2019-03-02 22:00:00'],
                ['legacy_id' => 505, 'date' => 7, 'from' => 1000003, 'body' => '不是雙方', 'at' => '2019-03-02 22:00:00'],
                ['legacy_id' => 506, 'date' => 7, 'from' => 1000002, 'body' => '  ', 'at' => '2019-03-02 22:00:00'],
            ]));

            $this->artisan('legacy:import-content', ['dir' => $dir])
                ->expectsOutputToContain('dateguestbook：匯入 2、已經有 0、略過 4（約會沒搬進來 1、留言的人沒搬進來 1、留言的人不是約會雙方 1、沒有內容 1）')
                ->assertSuccessful();

            $m = Meetup::where('legacy_source', 'private_date')->where('legacy_id', 7)->sole();
            $first = MeetupMessage::where('legacy_source', 'private_date_guestbook')->where('legacy_id', 501)->sole();
            $this->assertSame([$m->id, $a->id, "第一行\n<第二行>"], [$first->meetup_id, $first->user_id, $first->body]);
            $this->assertSame('2019-03-02 21:15:00', $first->created_at->format('Y-m-d H:i:s')); // 保留舊站時間
            $this->assertSame($b->id, MeetupMessage::where('legacy_id', 502)->value('user_id'));

            // 重跑不重複
            $this->artisan('legacy:import-content', ['dir' => $dir])
                ->expectsOutputToContain('dateguestbook：匯入 0、已經有 2')->assertSuccessful();
            $this->assertSame(2, MeetupMessage::count());

            // 搬來的留言雙方看得到
            $this->actingAs($b)->get("/dates/{$m->id}")->assertOk()->assertSee('&lt;第二行&gt;', false);
        } finally {
            foreach (glob("{$dir}/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    // 小布 12/12 審 0.45.84：約會留言跟紙條同型，網路慢重送或兩個分頁連送同一則只存一次
    public function test_same_message_twice_in_a_row_is_saved_once(): void
    {
        [$he, $she, $m] = $this->pair();
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => '那天門口見'])->assertRedirect();
        $this->actingAs($he)->from("/dates/{$m->id}")->post("/dates/{$m->id}/messages", ['body' => '那天門口見'])
            ->assertRedirect("/dates/{$m->id}")->assertSessionHas('status', '剛剛已經送出了，不用再按一次。');
        $this->assertSame(1, MeetupMessage::count());
        // 內容不同照常送出
        $this->actingAs($he)->post("/dates/{$m->id}/messages", ['body' => '我會早點到'])->assertRedirect();
        $this->assertSame(2, MeetupMessage::count());
    }
}
