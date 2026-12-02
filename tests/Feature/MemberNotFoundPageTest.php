<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 已登入看不存在的會員頁：要是我們自己的 404 頁（頁首保持登入），不是 Laravel 最陽春的英文錯誤頁。
// 2026-12-03 驗 Asana 1220531247382617 時在公測站發現：版面對字串的 route('user') 呼叫 ->is() 丟例外。
class MemberNotFoundPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_member_shows_our_404_page_with_logged_in_header(): void
    {
        $u = User::factory()->create(['name' => '在線的人']);
        Profile::create(['user_id' => $u->id, 'gender' => '男']);

        foreach (['/members/999999', '/members/999999/block', '/notes/999999', '/diaries/999999', '/nope'] as $path) {
            $html = $this->actingAs($u)->get($path)->assertNotFound()->getContent();
            $this->assertStringContainsString('<title>找不到這一頁｜愛諾園</title>', $html, $path);
            $this->assertStringNotContainsString('An Error Occurred', $html, $path);
            $this->assertStringContainsString('傳紙條', $html, $path . '：頁首選單還在（登入狀態）');
        }
    }

    public function test_bottom_nav_still_marks_my_own_profile_only(): void
    {
        $me = User::factory()->create(['name' => '我']);
        Profile::create(['user_id' => $me->id, 'gender' => '男']);
        $other = User::factory()->create(['name' => '別人']);
        Profile::create(['user_id' => $other->id, 'gender' => '女']);

        $mine = $this->actingAs($me)->get(route('members.show', $me))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/me"\s+aria-current="page"#', $mine);
        $theirs = $this->actingAs($me)->get(route('members.show', $other))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('#<a href="[^"]*/me"\s+aria-current="page"#', $theirs);
    }
}
