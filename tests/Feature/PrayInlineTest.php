<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 阿們／為你禱告當場更新（熊叔叔 2026-12-02「心情日記牆點下阿門應該即時更新不是送出重整頁面」）
class PrayInlineTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    public function test_json_request_toggles_and_returns_state_and_count(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        $third = $this->member('第三人');
        $d = Diary::factory()->create(['user_id' => $other->id]);
        $this->actingAs($third)->post(route('diaries.pray', $d), ['from' => 'wall']);

        $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall'])
            ->assertOk()->assertExactJson(['on' => true, 'count' => 2, 'message' => '阿們！謝謝您的回應。']);
        $this->assertSame(2, $d->prayers()->count());

        $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall'])
            ->assertOk()->assertExactJson(['on' => false, 'count' => 1, 'message' => '已經取消阿們。']);
        $this->assertSame(1, $d->prayers()->count());
    }

    // 帶 want：照它設定，同一個請求送兩次結果一樣（重送不會被切回去；小布 2026-12-02 審查）
    public function test_want_makes_request_idempotent(): void
    {
        $me = $this->member('我');
        $d = Diary::factory()->create(['user_id' => $this->member('別人')->id]);

        foreach ([1, 2] as $_) {
            $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall', 'want' => 'on'])
                ->assertOk()->assertJson(['on' => true, 'count' => 1]);
        }
        $this->assertSame(1, $d->prayers()->count());
        foreach ([1, 2] as $_) {
            $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall', 'want' => 'off'])
                ->assertOk()->assertJson(['on' => false, 'count' => 0]);
        }
        $this->assertSame(0, $d->prayers()->count());
        // 亂給的 want 當成沒帶：照舊切換
        $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall', 'want' => 'maybe'])->assertJson(['on' => true]);
    }

    // 沒有 JS：照舊轉回原頁
    public function test_plain_form_post_still_redirects(): void
    {
        $me = $this->member('我');
        $d = Diary::factory()->create(['user_id' => $this->member('別人')->id]);

        $this->actingAs($me)->post(route('diaries.pray', $d), ['from' => 'wall'])->assertRedirect()->assertSessionHas('status');
    }

    // 看不到的日記用 JSON 打也一樣 404，不會多一筆
    public function test_json_request_to_hidden_diary_is_404(): void
    {
        $me = $this->member('我');
        $d = Diary::factory()->create(['user_id' => $this->member('別人')->id, 'visibility' => 'private']);

        $this->actingAs($me)->postJson(route('diaries.pray', $d), ['from' => 'wall'])->assertNotFound();
        $this->assertSame(0, $d->prayers()->count());
    }

    public function test_wall_form_has_inline_hooks_and_script(): void
    {
        $me = $this->member('我');
        Diary::factory()->create(['user_id' => $this->member('別人')->id]);

        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<form method="POST" action="[^"]*\/pray" data-pray-inline data-allow-resubmit>/', $html); // 不加 data-allow-resubmit 的話 once.js 會把按鈕換成「送出中…」鎖 8 秒（12/15）
        $this->assertStringContainsString('<span data-pray-count>0</span>', $html);
        $this->assertStringContainsString('js/pray-inline.js', $html);
    }
}
