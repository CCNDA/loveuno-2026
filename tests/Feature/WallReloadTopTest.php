<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 公測回饋（熊叔叔 12/24 轉）：日記牆往下滑再重新整理要回頁首；從日記頁按「上一頁」回來要停在原位。
// 動作在 js/wall-reload-top.js，畫面另用 WebKit iPhone 13 實測（重新整理 → 0；上一頁 → 原位）
class WallReloadTopTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_wall_loads_reload_top_script_in_head_without_defer(): void
    {
        $html = $this->actingAs($this->member())->get('/')->assertOk()->getContent();
        $head = substr($html, 0, strpos($html, '</head>'));
        // 要在 <head> 同步執行，瀏覽器還原捲動位置之前就設好；加 defer 就太晚了
        $this->assertMatchesRegularExpression('#<script src="[^"]*js/wall-reload-top\.js\?v=[^"]+"></script>#', $head);
    }

    public function test_other_pages_do_not_load_it(): void
    {
        $me = $this->member();
        $diary = Diary::factory()->create(['user_id' => $me->id]);
        // 日記內文頁、訪客首頁照瀏覽器原本的做法（長文重新整理留在原處是對的）
        $this->actingAs($me)->get(route('diaries.show', $diary))->assertOk()->assertDontSee('wall-reload-top.js', false);
        auth()->logout();
        $this->get('/')->assertOk()->assertDontSee('wall-reload-top.js', false);
    }

    public function test_script_only_touches_reload_and_restores_auto_on_leave(): void
    {
        $js = file_get_contents(public_path('js/wall-reload-top.js'));
        // 只有重新整理才改 manual
        $this->assertStringContainsString("nav.type === 'reload'", $js);
        $this->assertStringContainsString('if (!reload) { return; }', $js);
        $this->assertStringContainsString("history.scrollRestoration = 'manual';", $js);
        // 離開時改回 auto：按「上一頁」回來瀏覽器才會還原原本的位置
        $this->assertStringContainsString("addEventListener('pagehide', function () { history.scrollRestoration = 'auto'; });", $js);
        // 帶錨點（#d123）不動
        $this->assertStringContainsString('location.hash) { return; }', $js);
    }
}
