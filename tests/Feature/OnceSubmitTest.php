<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 熊叔叔 12/11 TG「傳紙條 連續按到兩次沒做防呆」：同一則回覆存成兩則
class OnceSubmitTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    public function test_same_note_twice_in_a_row_is_saved_once(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        // 0.45.83 起要先是普通好友才能傳紙條
        $this->befriend($a, $b);

        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '不知道直接回覆可以算嗎？'])->assertRedirectContains('/notes/thread/'); // 0.45.83 起紙條要標題、送出後轉到討論串
        $this->actingAs($a)->from("/notes/{$b->id}")->post("/notes/{$b->id}", ['title' => '標題', 'body' => '不知道直接回覆可以算嗎？'])
            ->assertRedirect("/notes/{$b->id}")->assertSessionHas('status', '剛剛已經送出了，不用再按一次。');

        $this->assertSame(1, Note::count());
    }

    public function test_different_content_or_other_recipient_still_goes_through(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $c = $this->member('丙');
        // 0.45.83 起要先是普通好友才能傳紙條
        $this->befriend($a, $b);
        $this->befriend($a, $c);
        $this->befriend($c, $b);

        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '第一張']);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '第二張']);
        $this->actingAs($a)->post("/notes/{$c->id}", ['title' => '標題', 'body' => '第一張']);
        // 別人送一樣的內容也不受影響
        $this->actingAs($c)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '第一張']);

        $this->assertSame(4, Note::count());
    }

    public function test_same_content_again_after_the_window_is_allowed(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        // 0.45.83 起要先是普通好友才能傳紙條
        $this->befriend($a, $b);

        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '阿們']);
        $this->travel(11)->seconds();
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '阿們']);

        $this->assertSame(2, Note::count());
    }

    public function test_failed_first_try_does_not_block_the_retry(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $long = str_repeat('長', 1001);
        // 0.45.83 起要先是普通好友才能傳紙條
        $this->befriend($a, $b);

        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => $long])->assertSessionHasErrors('body');
        // 同樣內容馬上再送：還是要看到驗證錯誤，不是「已經送出了」
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => $long])->assertSessionHasErrors('body');
        $this->assertSame(0, Note::count());
        // 改好之後送出（內容不同）當然可以
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '短一點'])->assertSessionHasNoErrors();
        $this->assertSame(1, Note::count());
    }

    // 小布 12/11 審查：送禮第一步回的是確認頁（200），不能當成「已送出」把鑰匙留著
    public function test_gift_confirm_page_twice_shows_confirm_both_times(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        \App\Support\Points::award($a, 'test', 'seed', 10, '測試用');

        $this->actingAs($a)->post("/members/{$b->id}/gift", ['item' => 11, 'message' => '平安'])->assertOk()->assertSee('確認送禮物給 乙');
        // 確認頁按「回去修改」、什麼都沒改又按送出 → 還是確認頁，不是「已經送出了」
        $this->actingAs($a)->post("/members/{$b->id}/gift", ['item' => 11, 'message' => '平安'])->assertOk()->assertSee('確認送禮物給 乙');
        $this->assertSame(0, \App\Models\Gift::count());
    }

    public function test_gift_send_twice_in_a_row_is_sent_and_charged_once(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        \App\Support\Points::award($a, 'test', 'seed', 10, '測試用');
        $before = (int) \Illuminate\Support\Facades\DB::table('users')->where('id', $a->id)->value('points');

        $send = ['step' => 'send', 'item' => 11, 'message' => '平安'];
        $this->actingAs($a)->post("/members/{$b->id}/gift", $send)->assertRedirect("/members/{$b->id}");
        $this->actingAs($a)->from("/members/{$b->id}/gift")->post("/members/{$b->id}/gift", $send)
            ->assertSessionHas('status', '剛剛已經送出了，不用再按一次。');

        $this->assertSame(1, \App\Models\Gift::count());
        $after = (int) \Illuminate\Support\Facades\DB::table('users')->where('id', $a->id)->value('points');
        $this->assertLessThanOrEqual(3, $before - $after); // 只扣一次（3 點；第一次送出可能另加每日登入 1 點）
    }

    // 小布 12/11：iPhone 上傳的照片檔名常常都是 image.jpg → 要比內容，不是比檔名
    public function test_album_compares_photo_content_not_file_name(): void
    {
        \Illuminate\Support\Facades\Storage::fake('avatars');
        $a = $this->member('甲');
        $photo = fn (int $w) => \Illuminate\Http\UploadedFile::fake()->image('image.jpg', $w, 400);

        $this->actingAs($a)->post('/me/album', ['photos' => [$photo(400)]])->assertRedirect();
        $this->actingAs($a)->post('/me/album', ['photos' => [$photo(401)]])->assertRedirect(); // 同檔名、不同照片
        $this->assertSame(2, \App\Models\AlbumPhoto::count());

        $this->actingAs($a)->post('/me/album', ['photos' => [$photo(401)]])
            ->assertSessionHas('status', '剛剛已經送出了，不用再按一次。'); // 同一張又傳一次
        $this->assertSame(2, \App\Models\AlbumPhoto::count());
    }

    public function test_layout_loads_the_front_end_guard(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');

        $this->actingAs($a)->get("/notes/{$b->id}")->assertOk()->assertSee('js/once.js', false);
    }
}
