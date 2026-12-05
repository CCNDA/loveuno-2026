<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryPrayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 自己的日記：阿們那顆是看「誰按了」的名單，名單只有作者看得到（熊叔叔 2026-12-05）
class DiaryAmenListTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        return User::factory()->create(['name' => $name, 'phone_verified_at' => now()]);
    }

    public function test_owner_sees_who_said_amen_and_others_do_not(): void
    {
        [$me, $a, $b] = [$this->member('作者'), $this->member('阿們甲'), $this->member('阿們乙')];
        $d = $me->diaries()->create(['title' => '今天', 'body' => '內文', 'visibility' => 'public', 'is_prayer' => false, 'published_on' => today()]);
        DiaryPrayer::create(['diary_id' => $d->id, 'user_id' => $a->id]);
        DiaryPrayer::create(['diary_id' => $d->id, 'user_id' => $b->id]);

        // 作者：單篇頁有名單（兩個人、新的在前），阿們那顆是連到名單的連結、不是送出按鈕
        $html = $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString('id="amens"', $html);
        $this->assertStringContainsString('說阿們的人（2）', $html);
        $this->assertLessThan(strpos($html, '阿們甲</span>'), strpos($html, '阿們乙</span>'));
        $this->assertStringContainsString('href="' . route('diaries.show', $d) . '#amens"', $html);
        $this->assertStringNotContainsString('action="' . route('diaries.pray', $d) . '"', $html);

        // 別人：沒有名單，阿們照舊是可以按的按鈕
        $other = $this->actingAs($a)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="amens"', $other);
        $this->assertStringNotContainsString('阿們乙</span>', $other);
        $this->assertStringContainsString('action="' . route('diaries.pray', $d) . '"', $other);
    }

    public function test_empty_list_and_prayer_wording(): void
    {
        $me = $this->member('作者');
        $d = $me->diaries()->create(['title' => '請為我禱告', 'body' => '內文', 'visibility' => 'public', 'is_prayer' => true, 'published_on' => today()]);
        $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()
            ->assertSee('為你禱告的人（0）')->assertSee('還沒有人按「為你禱告」。');
    }

    public function test_blocked_or_inactive_people_are_not_listed(): void
    {
        [$me, $gone] = [$this->member('作者'), $this->member('停用的人')];
        $d = $me->diaries()->create(['title' => '今天', 'body' => '內文', 'visibility' => 'public', 'is_prayer' => false, 'published_on' => today()]);
        DiaryPrayer::create(['diary_id' => $d->id, 'user_id' => $gone->id]);
        $gone->forceFill(['is_active' => false])->save();
        $this->actingAs($me)->get(route('diaries.show', $d))->assertOk()->assertSee('說阿們的人（0）')->assertDontSee('停用的人</span>', false);
    }
}
