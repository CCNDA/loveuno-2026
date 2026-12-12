<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 熊叔叔 2026-12-12 TG 甲「鉛筆鈕改成日記那種」：個人頁三個區塊的編輯鈕跟日記齒輪同款（edit-badge.svg），只有本人看得到
class ProfileSectionEditButtonTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender, string $pref): User
    {
        $u = User::factory()->create(["name" => $name]);
        Profile::create(["user_id" => $u->id, "gender" => $gender, "birth_year" => 1990, "marital" => "未婚", "live_place" => "台北", "pref_gender" => $pref]);

        return $u;
    }

    public function test_owner_sees_badge_edit_buttons_others_do_not(): void
    {
        Storage::fake("avatars");
        $me = $this->member("本人", "女", "男");
        $other = $this->member("別人", "男", "女");

        // 個人資料、自我介紹在同一頁；相簿是 ?tab=album
        $html = $this->actingAs($me)->get("/members/{$me->id}")->assertOk()->getContent()
            . $this->actingAs($me)->get("/members/{$me->id}?tab=album")->assertOk()->getContent();
        foreach (["profile.edit" => "編輯個人資料", "profile.intro" => "編輯自我介紹", "album.edit" => "編輯個人相簿"] as $route => $label) {
            $this->assertMatchesRegularExpression("#<a class=\"section-edit\" href=\"" . preg_quote(route($route), "#") . "\"><img src=\"[^\"]*images/brand/edit-badge\.svg(?:\?v=[^\"]*)?\" alt=\"\"[^>]*><span class=\"visually-hidden\">{$label}</span></a>#u", $html);
        }

        $html = $this->actingAs($other)->get("/members/{$me->id}")->assertOk()->getContent()
            . $this->actingAs($other)->get("/members/{$me->id}?tab=album")->assertOk()->getContent();
        $this->assertStringNotContainsString("section-edit", $html);
    }
}
