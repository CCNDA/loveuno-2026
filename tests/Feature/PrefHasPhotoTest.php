<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 交友條件「只認識有大頭照的人」（熊叔叔 2026-11-30 TG「交友條件應該要設定是否要有頭像」）
class PrefHasPhotoTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender, array $profile = []): User
    {
        $u = User::factory()->create(['name' => $name]);
        $p = Profile::create(['user_id' => $u->id, 'gender' => $gender, 'live_place' => '台北市', 'birth_year' => 1990, 'marital' => '未婚']);
        if ($profile) {
            $p->forceFill($profile)->save(); // photo_path／photo_status 不在 fillable，要 forceFill
        }

        return $u;
    }

    public function test_checkbox_saves_and_unchecks(): void
    {
        $me = $this->member('我', '男');
        $this->actingAs($me)->get('/center/preferences')->assertOk()->assertSee('只認識有大頭照的人');

        // 自動存檔送 JSON（勾選框送 true／false）
        $this->actingAs($me)->patchJson(route('center.preferences.patch'), ['pref_has_photo' => true])->assertOk();
        $this->assertTrue((bool) $me->profile->fresh()->pref_has_photo);
        $this->actingAs($me)->patchJson(route('center.preferences.patch'), ['pref_has_photo' => false])->assertOk();
        $this->assertFalse((bool) $me->profile->fresh()->pref_has_photo);

        // 一般表單送出：沒勾就不會送來＝不拘
        $me->profile->forceFill(['pref_has_photo' => true])->save();
        $this->actingAs($me)->put(route('center.preferences.update'), [])->assertRedirect();
        $this->assertFalse((bool) $me->profile->fresh()->pref_has_photo);
    }

    public function test_list_and_suggestions_only_approved_photo_when_checked(): void
    {
        $me = $this->member('看的人', '男');
        $me->profile->forceFill(['pref_gender' => '女', 'preferences_saved_at' => now()])->save();
        $this->member('晨光姊妹', '女', ['photo_path' => 'p/ok.jpg', 'photo_status' => 'approved']);
        $this->member('審核中姊妹', '女', ['photo_path' => 'p/wait.jpg', 'photo_status' => 'pending']);
        $this->member('沒照片姊妹', '女');

        // 沒勾：三位都列
        $this->actingAs($me)->get('/members')->assertSee('晨光姊妹')->assertSee('審核中姊妹')->assertSee('沒照片姊妹');

        // 勾了：只列通過審核的大頭照；認識朋友上方條件摘要寫「有大頭照」
        $me->profile->forceFill(['pref_has_photo' => true])->save();
        $list = $this->actingAs($me)->get('/members')->assertOk();
        $list->assertSee('晨光姊妹')->assertDontSee('審核中姊妹')->assertDontSee('沒照片姊妹')->assertSee('有大頭照'); // 最後一項是條件摘要

        $home = $this->actingAs($me)->get('/')->getContent();
        $start = strpos($home, 'id="suggest-title"');
        $sug = substr($home, $start, strpos($home, '</section>', $start) - $start);
        $this->assertStringContainsString('晨光姊妹', $sug);
        $this->assertStringNotContainsString('審核中姊妹', $sug);
        $this->assertStringNotContainsString('沒照片姊妹', $sug);
    }
}
