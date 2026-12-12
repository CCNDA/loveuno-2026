<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 熊叔叔 12/12「動態牆按不到頁尾」選乙：日記牆加「到頁尾」鈕。動作（停自動載入、捲到頁尾）在 js/wall-scroll.js，畫面另用瀏覽器實測
class WallFooterJumpTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_wall_has_footer_jump_button_hidden_until_scrolled(): void
    {
        $me = $this->member('我');
        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        // 一開始藏著（JS 捲過第一個畫面才打開），是真的按鈕、有看得到的字
        $this->assertMatchesRegularExpression('/<button type="button" class="wall-jump" data-wall-jump hidden>.*<span>到頁尾<\/span><\/button>/s', $html);
        $this->assertStringContainsString('<footer class="site-footer">', $html);
        $this->assertStringContainsString('js/wall-scroll.js', $html);
    }

    public function test_guest_intro_page_has_no_jump_button(): void
    {
        $this->get('/')->assertOk()->assertDontSee('data-wall-jump', false);
    }

    public function test_script_pauses_auto_load_and_resumes_on_click(): void
    {
        $js = file_get_contents(public_path('js/wall-scroll.js'));
        $this->assertStringContainsString("document.querySelector('[data-wall-jump]')", $js);
        $this->assertStringContainsString('paused = true;', $js);
        $this->assertStringContainsString("if (!more || paused) { return; }", $js);
        // 停下來以後自己按「載入更多」：恢復自動載入
        $this->assertStringContainsString("paused = false;\n        load(more);", $js);
        // 減少動態效果時不要平滑捲動
        $this->assertStringContainsString("prefers-reduced-motion: reduce", $js);
        // 小布 12/12：抓到一半按「到頁尾」，那批回來後再捲回頁尾；焦點移到頁尾
        $this->assertStringContainsString("if (paused) { toFooter(); return; }", $js);
        $this->assertStringContainsString("footer.focus({ preventScroll: true });", $js);
    }
}
