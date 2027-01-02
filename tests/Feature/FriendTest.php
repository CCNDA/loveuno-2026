<?php

namespace Tests\Feature;

use App\Models\Friendship;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FriendTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name = '會員'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    public function test_relationship_shows_on_profile_and_list(): void
    {
        $me = $this->member('我');
        $you = $this->member('你');
        $this->actingAs($me)->get("/members/{$you->id}")->assertSee('與您關係：<strong>路人甲</strong>', false)->assertDontSee('解除關係');
        $this->actingAs($me)->get("/members/{$me->id}")->assertDontSee('與您關係')->assertSee(route('friends.index'), false);

        Friendship::raise($you, $me, 1);
        $this->actingAs($me)->get("/members/{$you->id}")->assertSee('與您關係：<strong>普通好友</strong>', false)->assertSee(route('friends.confirm', $you), false);
        $me->profile->forceFill(['pref_gender' => '女'])->save(); // 沒設交友條件不列人（11/4）
        $this->actingAs($me)->get('/members')->assertSee('<p class="member-name member-name-level">你 <span class="member-level"><span class="visually-hidden">與您關係：</span>普通好友</span></p>', false); // 12/20 熊叔叔：放在名字旁邊
    }

    public function test_one_row_per_pair_and_only_goes_up(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        Friendship::raise($a, $b, 2);
        Friendship::raise($b, $a, 1); // 反過來、比較低：不變
        $this->assertSame(1, Friendship::count());
        $this->assertSame(2, Friendship::between($b, $a)->level);
        Friendship::raise($b, $a, 3);
        $this->assertSame(3, Friendship::between($a, $b)->level);
    }

    public function test_notes_both_ways_raise_to_chat_friend(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        Friendship::raise($a, $b, 1);
        for ($i = 0; $i < Friendship::CHAT_NOTES; $i++) {
            $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => "甲的第{$i}則"]);
        }
        $this->assertSame(1, Friendship::between($a, $b)->level); // 只有一邊傳：不升
        for ($i = 0; $i < Friendship::CHAT_NOTES; $i++) {
            $this->actingAs($b)->post("/notes/{$a->id}", ['title' => '標題', 'body' => "乙的第{$i}則"]);
        }
        $this->assertSame(2, Friendship::between($a, $b)->level);
    }

    public function test_notes_do_not_make_strangers_friends(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        for ($i = 0; $i < Friendship::CHAT_NOTES; $i++) {
            $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => "a{$i}"]);
            $this->actingAs($b)->post("/notes/{$a->id}", ['title' => '標題', 'body' => "b{$i}"]);
        }
        $this->assertNull(Friendship::between($a, $b));
    }

    public function test_unfriend_asks_first_then_removes(): void
    {
        $me = $this->member('我');
        $you = $this->member('你');
        $stranger = $this->member('路人');
        Friendship::raise($me, $you, 2);

        $this->actingAs($me)->get("/members/{$stranger->id}/unfriend")->assertNotFound();
        $this->actingAs($me)->get("/members/{$you->id}/unfriend")->assertOk()->assertSee('聊天好友')->assertSee('確定解除');
        $this->actingAs($me)->delete("/members/{$you->id}/friend")->assertRedirect('/friends');
        $this->assertNull(Friendship::between($me, $you));
        $this->actingAs($me)->delete("/members/{$you->id}/friend")->assertNotFound();
    }

    public function test_friends_page_groups_by_level_and_hides_blocked(): void
    {
        $me = $this->member('我');
        $real = $this->member('真實的朋友');
        $chat = $this->member('聊天的朋友');
        $plain = $this->member('普通的朋友');
        Friendship::raise($me, $real, 3);
        Friendship::raise($chat, $me, 2);
        Friendship::raise($me, $plain, 1);

        $this->actingAs($me)->get('/friends')->assertOk()
            ->assertSeeInOrder(['真實好友（1）', '真實的朋友', '聊天好友（1）', '聊天的朋友', '普通好友（1）', '普通的朋友']);

        // 封鎖：好友關係一起解除
        $this->actingAs($me)->post("/members/{$plain->id}/block");
        $this->assertNull(Friendship::between($me, $plain));
        $this->actingAs($me)->get('/friends')->assertSee('普通好友（0）')->assertDontSee(route('members.show', $plain), false); // 提示訊息裡有名字，所以看連結
    }

    // 會員 #1017806 反映：已關閉的帳號還在好友名單上，點進去是 404（熊叔叔 12/24 選甲「只是不顯示」；Asana 1221820495170009）
    public function test_friends_page_hides_accounts_members_cannot_open_but_keeps_the_friendship(): void
    {
        $me = $this->member('我');
        $open = $this->member('開著的朋友');
        $hidden = [
            '停用的朋友' => ['is_active' => false],
            '舊站關檔的朋友' => ['legacy_profile_hidden' => true],
            '久未登入的朋友' => ['legacy_dormant_hidden' => true],
            '信箱沒驗證的朋友' => ['email_verified_at' => null],
            '手機過期的朋友' => ['phone_verified_at' => now()->subMonthsNoOverflow(13)],
            '還沒開通的朋友' => ['profile_completed_at' => null],
        ];
        Friendship::raise($me, $open, 1);
        $users = [];
        foreach ($hidden as $name => $attrs) {
            $u = $this->member($name);
            $u->forceFill($attrs)->save();
            Friendship::raise($u, $me, 1);
            $users[$name] = $u;
        }

        $page = $this->actingAs($me)->get('/friends')->assertOk()
            ->assertSee('普通好友（1）')->assertSee('開著的朋友')->assertSee(route('members.show', $open), false);
        foreach ($users as $name => $u) {
            $page->assertDontSee($name)->assertDontSee(route('members.show', $u), false);
            // 跟會員頁一致：名單上不列的，點進去本來就是 404
            $this->actingAs($me)->get(route('members.show', $u))->assertNotFound();
            // 只是不顯示：關係還在，對方回來就會再出現
            $this->assertNotNull(Friendship::between($me, $u), $name);
        }
        $this->actingAs($me)->get(route('members.show', $open))->assertOk();

        // 管理員打得開那些會員頁，但自己的好友名單一樣不列
        $me->forceFill(['is_admin' => true])->save();
        $page = $this->actingAs($me->fresh())->get('/friends')->assertOk()->assertSee('普通好友（1）');
        foreach ($users as $name => $u) {
            $page->assertDontSee($name);
        }
        $this->get(route('members.show', $users['舊站關檔的朋友']))->assertOk();
        $me->forceFill(['is_admin' => false])->save();
        $this->actingAs($me->fresh());

        // 重新開啟（例：舊站打開檔案）→ 回到名單
        $users['舊站關檔的朋友']->forceFill(['legacy_profile_hidden' => false])->save();
        $this->actingAs($me)->get('/friends')->assertSee('普通好友（2）')->assertSee('舊站關檔的朋友');
    }
}
