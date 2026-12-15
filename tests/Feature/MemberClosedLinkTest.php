<?php

namespace Tests\Feature;

use App\Models\Gift;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 2026-12-15 網友回報 #5～#7：禮物上點對方名字出現 Page Not Found（對方沒手機認證，新站別人看是 404）。
// 熊叔叔 TG 選乙：維持看不到，但不放連結，名字旁寫「對方尚未完成認證」。
class MemberClosedLinkTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, array $attrs = []): User
    {
        $u = User::factory()->create(['name' => $name] + $attrs);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    private function gift(User $from, User $to): void
    {
        (new Gift)->forceFill(['sender_id' => $from->id, 'recipient_id' => $to->id, 'item' => 1, 'message' => '平安', 'sent_on' => today()])->save();
    }

    public function test_profile_open_to_matches_member_page(): void
    {
        $me = $this->member('我');
        $ok = $this->member('有認證');
        $nophone = $this->member('沒手機', ['phone_verified_at' => null]);
        $old = $this->member('過期', ['phone_verified_at' => now()->subMonths(13)]);
        foreach ([[$ok, true], [$nophone, false], [$old, false]] as [$u, $open]) {
            $this->assertSame($open, $u->profileOpenTo($me), $u->name);
            $this->actingAs($me)->get(route('members.show', $u))->assertStatus($open ? 200 : 404);
        }
        $this->assertTrue($nophone->profileOpenTo($nophone));
        $this->assertTrue($nophone->profileClosedForVerification());
        $this->assertFalse($ok->profileClosedForVerification());
    }

    public function test_gift_list_has_no_dead_link_for_unverified_member(): void
    {
        $me = $this->member('我');
        $nophone = $this->member('沒手機的人', ['phone_verified_at' => null]);
        $ok = $this->member('有認證的人');
        $this->gift($nophone, $me);
        $this->gift($ok, $me);

        $html = $this->actingAs($me)->get(route('gifts.index', ['with' => $nophone->id]))->assertOk()->getContent()
            . $this->actingAs($me)->get(route('gifts.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="' . route('members.show', $nophone) . '"', $html);
        $this->assertStringContainsString('沒手機的人<small class="member-closed-note">（對方尚未完成認證）</small>', $html);
        $this->assertStringContainsString('href="' . route('members.show', $ok) . '">有認證的人</a>', $html);
    }

    public function test_love_story_page_has_no_link_to_someone_who_blocked_me(): void
    {
        // 小布 12/15 審查：故事頁沒先排除封鎖，封鎖了我的人名字還有連結、點了 404
        $me = $this->member('我');
        $he = $this->member('男方');
        $she = $this->member('女方');
        $story = new \App\Models\LoveStory;
        $story->forceFill(['submitter_id' => $she->id, 'male_id' => $he->id, 'female_id' => $she->id, 'title' => '見證', 'body' => '感謝主', 'status' => 'approved', 'approved_at' => now()])->save();
        $this->actingAs($he)->post(route('blocks.store', $me))->assertRedirect();
        $html = $this->actingAs($me)->get(route('love-stories.show', $story))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="' . route('members.show', $he) . '"', $html);
        $this->assertStringContainsString('<span class="member-closed">男方</span>', $html);
        $this->assertStringContainsString('href="' . route('members.show', $she) . '">女方</a>', $html);
    }
}
