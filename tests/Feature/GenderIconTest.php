<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 性別圖示：認識朋友卡片、心情日記牆暱稱旁（熊叔叔 2026-12-02「性別圖示的位置是歪的」「心情日記牆上的暱稱旁應該要有性別識別圖示」）
class GenderIconTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender]);

        return $u;
    }

    public function test_wall_shows_gender_icon_beside_nickname(): void
    {
        $me = $this->member('看的人', '男');
        foreach ([['牆上姊妹', '女'], ['牆上弟兄', '男'], ['沒填性別', '']] as [$name, $g]) {
            $u = $this->member($name, $g);
            Diary::factory()->create(['user_id' => $u->id, 'title' => $name . '的日記']);
        }

        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/牆上姊妹<\/a>\s*<svg class="gender-icon gender-f"[^>]*aria-hidden="true"/u', $html);
        $this->assertMatchesRegularExpression('/牆上弟兄<\/a>\s*<svg class="gender-icon gender-m"/u', $html);
        // 旁邊沒有字，所以要給螢幕閱讀器一個看不見的說明
        $this->assertStringContainsString('<span class="visually-hidden">（姊妹）</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">（弟兄）</span>', $html);
        // 沒填性別：不出圖示
        $this->assertDoesNotMatchRegularExpression('/沒填性別<\/a>\s*<svg class="gender-icon/u', $html);
    }

    public function test_member_list_uses_svg_icon_not_text_symbol(): void
    {
        $me = $this->member('看的人', '男');
        $me->profile->forceFill(['pref_gender' => '女'])->save(); // 沒設交友條件不列人
        $this->member('名單姊妹', '女');

        $html = $this->actingAs($me)->get(route('members.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<svg class="gender-icon gender-f"', $html);
        $this->assertStringNotContainsString('♀', $html);
        $this->assertStringNotContainsString('♂', $html);
    }
}
