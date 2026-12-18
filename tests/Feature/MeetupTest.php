<?php

namespace Tests\Feature;

use App\Models\Friendship;
use App\Models\Meetup;
use App\Models\Profile;
use App\Models\User;
use App\Support\Points;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MeetupTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender = '女', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990]);
        Points::daily($u, 'daily_login'); // 先給掉今天的登入點，下面算點數才不會多 1

        return $u;
    }

    private function form(array $over = []): array
    {
        return array_merge(['meet_on' => today()->addDays(7)->toDateString(), 'meet_time' => '10:30', 'place' => '台北靈糧堂',
            'activity' => 'sunday', 'company' => 'friends', 'message' => '一起做主日吧'], $over);
    }

    private function pair(int $level = 2): array
    {
        $he = $this->member('弟兄', '男');
        $she = $this->member('姊妹');
        Points::award($he, 'test', 'seed', 29, '測試'); // 加上每日登入 1 點＝30
        if ($level > 0) {
            Friendship::raise($he, $she, $level);
        }

        return [$he->fresh(), $she];
    }

    public function test_must_be_chat_friends_and_costs_ten_points(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair(1);
        $this->actingAs($he)->get("/members/{$she->id}/date")->assertOk()->assertSee('要先跟 姊妹 成為「聊天好友」');
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form())->assertSessionHasErrors('meetup');
        $this->assertSame(0, Meetup::count());

        Friendship::raise($he, $she, 2);
        $this->actingAs($he)->get("/members/{$she->id}/date")->assertOk()->assertSee('邀請你(妳)於');
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form(['meet_on' => today()->toDateString(), 'meet_time' => '10:15', 'activity' => 'x']))
            ->assertSessionHasErrors(['meet_on', 'meet_time', 'activity']);
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form())->assertRedirect();
        $m = Meetup::sole();
        $this->assertSame('pending', $m->status);
        $this->assertSame(20, $he->fresh()->points);
        $this->actingAs($she)->get('/')->assertSee('您有 1 個約會邀請等您回覆');
        $this->actingAs($she)->getJson('/push/summary')->assertJsonFragment(['title' => '您有 1 個約會邀請等您回覆', 'body' => '']); // 沒設推播金鑰：沒有記準確文字，退回總數說法
        // 還沒結束的邀請不能再送一張（不會扣兩次）
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form())->assertSessionHasErrors('meetup');
        $this->assertSame(1, Meetup::count());
        $this->assertSame(20, $he->fresh()->points);
    }

    // 熊叔叔 12/11 TG「約會選項加一個其他」（Asana 1221412822373360）
    public function test_activity_other_can_be_chosen_and_shown(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair();
        $this->actingAs($he)->get("/members/{$she->id}/date")->assertOk()->assertSee('<option value="other"', false)->assertSee('其他');
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form(['activity' => 'other']))->assertRedirect()->assertSessionHasNoErrors();
        $m = Meetup::sole();
        $this->assertSame('other', $m->activity);
        $this->actingAs($she)->get(route('meetups.show', $m))->assertOk()->assertSeeInOrder(['活動類型', '其他']);
        $this->actingAs($he)->get(route('meetups.index'))->assertOk()->assertSee('其他');
    }

    public function test_not_enough_points_sends_nothing(): void
    {
        [$he, $she] = $this->pair();
        $poor = $this->member('沒點數', '男');
        Friendship::raise($poor, $she, 2);
        $this->actingAs($poor)->post("/members/{$she->id}/date", $this->form())
            ->assertSessionHasErrors(['meetup' => '愛諾積點不夠（邀請約會要 10 點）。可以到「會員中心 → 愛積點」看怎麼得到積點。']);
        $this->assertSame(0, Meetup::count());
        $this->assertSame(1, $poor->fresh()->points); // 只有每日登入的 1 點，沒有被扣
    }

    public function test_accept_attend_becomes_real_friends(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair();
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form());
        $m = Meetup::sole();
        $stranger = $this->member('路人');
        $this->actingAs($stranger)->get("/dates/{$m->id}")->assertNotFound();
        $this->actingAs($he)->post("/dates/{$m->id}/respond", ['decision' => 'accept', 'reply' => '好'])->assertForbidden(); // 只有被邀請的人

        $this->actingAs($she)->get("/dates/{$m->id}")->assertOk()->assertSee('弟兄 邀請您約會')->assertSee('台北靈糧堂');
        $this->actingAs($she)->post("/dates/{$m->id}/respond", ['decision' => 'maybe'])->assertSessionHasErrors('decision');
        // 熊叔叔 11/6：清單上直接按「參加」，想說的話可以不寫
        $this->actingAs($she)->post("/dates/{$m->id}/respond", ['decision' => 'accept'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['accepted', ''], [$m->fresh()->status, (string) $m->fresh()->reply]);
        $this->assertSame('accepted', $m->fresh()->status);
        // 約會日還沒到：不能確認出席
        $this->actingAs($she)->post("/dates/{$m->id}/attend", ['attended' => 'yes', 'closing_note' => '很開心'])->assertSessionHas('status', fn ($s) => str_contains($s, '狀態已經變了'));
        $this->assertSame('accepted', $m->fresh()->status);

        $this->travel(8)->days();
        $this->actingAs($he)->get("/dates/{$m->id}")->assertSee('等 姊妹 確認有沒有參加');
        $this->actingAs($he)->post("/dates/{$m->id}/attend", ['attended' => 'yes', 'closing_note' => 'x'])->assertForbidden(); // 邀請的人不能確認（舊站也是）
        $this->actingAs($she)->post("/dates/{$m->id}/attend", ['attended' => 'yes', 'closing_note' => '很開心'])->assertRedirect()
            ->assertSessionHas('status', '您和 弟兄 成為「真實好友」了！');
        $this->assertSame('attended', $m->fresh()->status);
        $this->assertSame(3, Friendship::between($he, $she)->level);
    }

    public function test_decline_cancel_and_expired(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair();
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form());
        [$a] = Meetup::orderBy('id')->get()->all();

        $this->actingAs($she)->post("/dates/{$a->id}/respond", ['decision' => 'decline', 'reply' => '那天有事'])->assertRedirect();
        $this->assertSame('declined', $a->fresh()->status);
        $this->actingAs($she)->post("/dates/{$a->id}/respond", ['decision' => 'accept', 'reply' => '改變主意'])->assertSessionHas('status', fn ($s) => str_contains($s, '狀態已經變了')); // 只能回一次
        $this->assertSame('declined', $a->fresh()->status);
        // 婉拒了就可以再邀請
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form(['meet_on' => today()->addDays(3)->toDateString()]))->assertRedirect();
        $b = Meetup::latest('id')->first();

        $this->actingAs($she)->post("/dates/{$b->id}/respond", ['decision' => 'accept', 'reply' => '好'])->assertRedirect();
        $this->actingAs($he)->post("/dates/{$b->id}/cancel", [])->assertSessionHasErrors('closing_note');
        $this->actingAs($he)->post("/dates/{$b->id}/cancel", ['closing_note' => '臨時出差'])->assertRedirect(); // 雙方都可以取消
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form(['meet_on' => today()->addDays(2)->toDateString()]))->assertRedirect();
        $c = Meetup::latest('id')->first();
        $this->assertSame(0, $he->fresh()->points); // 3 次 × 10 點，不退

        // 沒回覆、日期過了
        $this->travel(2)->days();
        $this->assertSame('expired', $c->fresh()->state());
        $this->actingAs($she)->post("/dates/{$c->id}/respond", ['decision' => 'accept', 'reply' => '好'])->assertSessionHas('status', fn ($s) => str_contains($s, '狀態已經變了'));
        $this->assertSame('pending', $c->fresh()->status);
        $this->actingAs($she)->get('/dates')->assertOk()->assertSee('超過約會時間，沒有回覆')->assertSee('婉拒了')->assertSee('取消了');
    }

    public function test_block_hides_and_admin_list_and_delete_account(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair();
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form());
        $m = Meetup::sole();
        $admin = $this->member('管理員', '女', ['is_admin' => true]);
        $this->actingAs($she)->get('/admin/dates')->assertForbidden();
        $this->actingAs($admin)->get('/admin/dates')->assertOk()->assertSee('台北靈糧堂');

        \Illuminate\Support\Facades\DB::table('blocks')->insert(['blocker_id' => $she->id, 'blocked_id' => $he->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($he)->get("/dates/{$m->id}")->assertNotFound();
        $this->actingAs($she)->get('/dates')->assertOk()->assertDontSee(route('meetups.show', $m), false);
    }

    // 選主日聚會但日期不是週日：提醒、不擋（小雙 12/14 補丁 2a5d316 的測試，改成約會頁＋個人首頁對話框共用表單）
    public function test_sunday_activity_warns_on_non_sunday_without_blocking(): void
    {
        Notification::fake();
        [$he, $she] = $this->pair();

        // 約會頁：有提醒區（預設藏起來）和腳本
        $this->actingAs($he)->get("/members/{$she->id}/date")
            ->assertOk()
            ->assertSee('<form id="meetup" tabindex="-1"', false)
            ->assertSee('data-sunday-check', false)
            ->assertSee('<p id="meet_on-sunday-hint" class="notice" role="status" aria-live="polite" data-sunday-hint  hidden >', false)
            ->assertSee('js/meetup-sunday.js', false);

        $tuesday = today()->addDays(2);
        while ($tuesday->dayOfWeek !== 2) {
            $tuesday = $tuesday->addDay();
        }
        $sunday = today()->addDays(2);
        while ($sunday->dayOfWeek !== 0) {
            $sunday = $sunday->addDay();
        }

        // 主日聚會＋週二（缺地點，回填表單）：顯示「不是週日」
        $this->actingAs($he)->from("/members/{$she->id}/date")
            ->post("/members/{$she->id}/date", $this->form(['meet_on' => $tuesday->toDateString(), 'activity' => 'sunday', 'place' => '']))
            ->assertRedirect("/members/{$she->id}/date");
        $this->actingAs($he)->get("/members/{$she->id}/date")
            ->assertOk()
            ->assertSee("提醒：您選的 {$tuesday->toDateString()} 是星期二，不是週日。");

        // 主日聚會＋週日：不提醒
        $this->actingAs($he)->from("/members/{$she->id}/date")
            ->post("/members/{$she->id}/date", $this->form(['meet_on' => $sunday->toDateString(), 'activity' => 'sunday', 'place' => '']))
            ->assertRedirect("/members/{$she->id}/date");
        $this->actingAs($he)->get("/members/{$she->id}/date")
            ->assertOk()
            ->assertDontSee('不是週日');

        // 不擋：週二照樣送得出去
        $this->actingAs($he)->post("/members/{$she->id}/date", $this->form(['meet_on' => $tuesday->toDateString(), 'activity' => 'sunday']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Meetup::count());
    }

    // 個人首頁的「約會」對話框（欄位前綴 d-）也有提醒區；對話框送出回填時同樣提醒
    public function test_sunday_hint_in_profile_dialog_uses_prefixed_id(): void
    {
        [$he, $she] = $this->pair();
        $html = $this->actingAs($he)->get("/members/{$she->id}")->assertOk()->getContent();
        $this->assertStringContainsString('<form id="d-meetup" tabindex="-1"', $html);
        $this->assertStringContainsString('<p id="d-meet_on-sunday-hint" class="notice" role="status" aria-live="polite" data-sunday-hint  hidden >', $html);
        $this->assertSame(1, substr_count($html, 'js/meetup-sunday.js'));

        $tuesday = today()->addDays(2);
        while ($tuesday->dayOfWeek !== 2) {
            $tuesday = $tuesday->addDay();
        }
        $this->actingAs($he)->from("/members/{$she->id}")
            ->post("/members/{$she->id}/date", $this->form(['_dialog' => 'date', 'meet_on' => $tuesday->toDateString(), 'activity' => 'sunday', 'place' => '']))
            ->assertRedirect();
        $html = $this->actingAs($he)->get("/members/{$she->id}")->assertOk()->getContent();
        $this->assertStringContainsString('<p id="d-meet_on-sunday-hint" class="notice" role="status" aria-live="polite" data-sunday-hint >提醒：您選的 ' . $tuesday->toDateString() . ' 是星期二，不是週日。', $html);
    }

    // 熊叔叔 11/6：約會邀請清單上，收到、還沒回覆的那封直接有「不參加」「參加」兩顆鈕
    public function test_index_has_quick_attend_buttons_for_pending_received(): void
    {
        [$he, $she] = [$this->member('甲', '男'), $this->member('乙', '女')];
        \App\Models\Friendship::raise($he, $she, 2);
        $m = new \App\Models\Meetup;
        $m->forceFill(['sender_id' => $he->id, 'recipient_id' => $she->id, 'meet_on' => now()->addDays(5)->toDateString(), 'meet_time' => '10:00',
            'place' => '教會', 'activity' => 'sunday', 'company' => 'friends', 'message' => '一起去？', 'status' => 'pending'])->save();
        $html = $this->actingAs($she)->get('/dates')->assertOk()->getContent();
        $this->assertStringContainsString('action="' . route('meetups.respond', $m) . '"', $html);
        $this->assertStringContainsString('value="decline"', $html);
        $this->assertStringContainsString('value="accept"', $html);
        $this->actingAs($he)->get('/dates')->assertOk()->assertDontSee('value="accept"', false); // 送出的人沒有這兩顆
        $this->actingAs($she)->post(route('meetups.respond', $m), ['decision' => 'decline'])->assertRedirect();
        $this->assertSame('declined', $m->fresh()->status);
    }
}
