<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 會員頁「封鎖這位會員」跳出對話框（熊叔叔 2026-11-30 TG「應該跟送禮一樣」）
class BlockDialogTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_member_page_has_block_dialog_and_fallback_link(): void
    {
        $me = $this->member('看的人');
        $other = $this->member('對方');
        $html = $this->actingAs($me)->get(route('members.show', $other))->assertOk()->getContent();

        $this->assertStringContainsString('href="' . route('blocks.confirm', $other) . '" data-dialog="block"', $html);
        // 關係列：檢舉、封鎖都是圖示＋文字的按鈕（熊叔叔 11/30「要符合畫面一致性」）；頁底不再有「封鎖這位會員…」
        $this->assertMatchesRegularExpression('#<ul class="rel-actions">.*?<span>檢舉</span>.*?<span>封鎖</span>.*?</ul>#s', $html);
        $this->assertStringNotContainsString('封鎖這位會員…', $html);
        $this->assertStringContainsString('<dialog id="dlg-block" class="member-dialog airmail"', $html);
        $this->assertStringContainsString('action="' . route('blocks.store', $other) . '"', $html);
        $this->assertSame(1, substr_count($html, 'js/member-dialogs.js')); // 不重複載入
    }

    public function test_no_block_dialog_on_my_own_page(): void
    {
        $me = $this->member('看的人');
        $html = $this->actingAs($me)->get(route('members.show', $me))->assertOk()->getContent();
        $this->assertStringNotContainsString('dlg-block', $html);
    }

    public function test_dialog_submit_blocks(): void
    {
        $me = $this->member('看的人');
        $other = $this->member('對方');
        $this->actingAs($me)->post(route('blocks.store', $other))->assertRedirect();
        $this->assertTrue($me->fresh()->hasBlocked($other));
    }
}
