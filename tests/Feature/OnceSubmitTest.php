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

        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '不知道直接回覆可以算嗎？'])->assertRedirect("/notes/{$b->id}");
        $this->actingAs($a)->from("/notes/{$b->id}")->post("/notes/{$b->id}", ['body' => '不知道直接回覆可以算嗎？'])
            ->assertRedirect("/notes/{$b->id}")->assertSessionHas('status', '剛剛已經送出了，不用再按一次。');

        $this->assertSame(1, Note::count());
    }

    public function test_different_content_or_other_recipient_still_goes_through(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $c = $this->member('丙');

        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '第一張']);
        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '第二張']);
        $this->actingAs($a)->post("/notes/{$c->id}", ['body' => '第一張']);
        // 別人送一樣的內容也不受影響
        $this->actingAs($c)->post("/notes/{$b->id}", ['body' => '第一張']);

        $this->assertSame(4, Note::count());
    }

    public function test_same_content_again_after_the_window_is_allowed(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');

        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '阿們']);
        $this->travel(11)->seconds();
        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '阿們']);

        $this->assertSame(2, Note::count());
    }

    public function test_failed_first_try_does_not_block_the_retry(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');
        $long = str_repeat('長', 1001);

        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => $long])->assertSessionHasErrors('body');
        // 同樣內容馬上再送：還是要看到驗證錯誤，不是「已經送出了」
        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => $long])->assertSessionHasErrors('body');
        $this->assertSame(0, Note::count());
        // 改好之後送出（內容不同）當然可以
        $this->actingAs($a)->post("/notes/{$b->id}", ['body' => '短一點'])->assertSessionHasNoErrors();
        $this->assertSame(1, Note::count());
    }

    public function test_layout_loads_the_front_end_guard(): void
    {
        $a = $this->member('甲');
        $b = $this->member('乙');

        $this->actingAs($a)->get("/notes/{$b->id}")->assertOk()->assertSee('js/once.js', false);
    }
}
