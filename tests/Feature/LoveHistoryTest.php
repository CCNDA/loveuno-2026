<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\LoveHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoveHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function answers(array $over = []): array
    {
        $a = [];
        foreach (LoveHistory::QUESTIONS as $k => [$label, $options]) {
            $a[$k] = $options[1];
        }

        return array_merge($a, $over);
    }

    public function test_questionnaire_saves_awards_points_and_shows(): void
    {
        $u = User::factory()->create(['name' => '我']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $this->actingAs($u)->get('/me/love')->assertRedirect(route('profile.edit') . '#love-title'); // 熊叔叔 11/6：戀愛履歷搬到個人資料頁下半
        $this->actingAs($u)->get('/me/edit')->assertOk()->assertSee('目前的感情狀態')->assertSee('對於與非基督徒交往的感覺');

        $this->actingAs($u)->put('/me/love', $this->answers(['cvcurrent' => '保留', 'cvnote' => '希望一起服事']))
            ->assertRedirect(route('profile.edit') . '#love-title');
        $this->assertSame('希望一起服事', $u->profile->fresh()->love_history['cvnote']);
        $this->assertSame(10, (int) DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'love')->value('amount'));

        $other = User::factory()->create();
        Profile::create(['user_id' => $other->id, 'gender' => '男', 'birth_year' => 1990]);
        $this->actingAs($other)->get("/members/{$u->id}?tab=intro")->assertSee('戀愛履歷')
            ->assertSeeInOrder(['只談過一次戀愛', '對愛情的期許', '希望一起服事', '希望的戀愛方式', '我的想法', '遠距離戀愛', '網路戀愛', '姊弟戀', '與非基督徒交往', '最難忘的一段', '對象', '交往時間', '分手原因'])
            ->assertDontSee('保留')->assertDontSee('目前的感情狀態');
        // 填寫頁和存的資料不變：答「保留」還在
        $this->assertSame('保留', $u->profile->fresh()->love_history['cvcurrent']);
    }

    // 會員檔案上「戀愛履歷」那一段的 HTML（沒有那一段回空字串）
    private function shown(array $answers): string
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'love_history' => $answers]);
        $me = User::factory()->create();
        Profile::create(['user_id' => $me->id, 'gender' => '男', 'birth_year' => 1990]);
        $html = $this->actingAs($me)->get("/members/{$u->id}")->assertOk()->getContent();
        $at = strpos($html, 'id="love-title"');
        if ($at === false) {
            $this->assertStringContainsString('這位會員還沒有寫自我介紹', $html);

            return '';
        }

        return substr($html, $at, strpos($html, '</main>', $at) - $at);
    }

    public function test_reserved_and_none_are_not_shown(): void
    {
        // 全部都是「保留」「無」「沒填」：跟沒填一樣
        $all = [];
        foreach (LoveHistory::QUESTIONS as $k => [$label, $options]) {
            $all[$k] = in_array('無', $options, true) ? '無' : '保留';
        }
        $this->assertSame('', $this->shown($all));
        $this->assertSame('', $this->shown([]));
        $this->assertSame('', $this->shown(['cvnote' => "  \n "]));

        // 「我們沒有分手」是答案，要顯示；同一張卡其他兩題不顯示
        $html = $this->shown(['cvmembreak' => '我們沒有分手'] + $all);
        $this->assertStringContainsString('<dt>分手原因</dt><dd>我們沒有分手</dd>', $html);
        foreach (['對象', '交往時間', '我的想法', '對愛情的期許', '希望的戀愛方式', 'pf-quick'] as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
    }

    public function test_each_card_alone(): void
    {
        $cards = ['pf-quick' => ['cvpast' => '沒有戀愛經驗'], 'love-hope-title' => ['cvnote' => '慢慢認識'],
            'love-thoughts-title' => ['cvfeelbreak' => '不合則分，沒什麼大不了'], 'love-memory-title' => ['cvmemreason' => '學到很多']];
        foreach ($cards as $mark => $answers) {
            $html = $this->shown($answers);
            $this->assertStringContainsString(array_values($answers)[0], $html);
            foreach (array_keys($cards) as $m) {
                $this->assertSame($m === $mark, str_contains($html, $m), "{$mark} 只填一題時 {$m}");
            }
        }
        // 只填希望的戀愛方式：標題就是那一題
        $html = $this->shown(['cvhopeway' => '細水長流的愛情']);
        $this->assertStringContainsString('<span>希望的戀愛方式</span>', $html);
        $this->assertStringNotContainsString('對愛情的期許', $html);
    }

    // 文字題只填「0」也是答案，不可以被當成沒填
    public function test_zero_is_an_answer(): void
    {
        $this->assertStringContainsString('<p class="love-text">0</p>', $this->shown(['cvnote' => '0']));
        $this->assertStringContainsString('<dd class="love-text">0</dd>', $this->shown(['cvmemreason' => '0']));
    }

    public function test_labels_match_their_questions_and_text_is_escaped(): void
    {
        $html = $this->shown(['cvfeelld' => '不確定', 'cvfeelweb' => '很想嘗試看看', 'cvfeelsister' => '完全不能接受', 'cvfeelhomo' => '看神的帶領',
            'cvnote' => "第一行\n<b>第二行</b>", 'cvmemreason' => '<i>原因</i>']);
        foreach (['遠距離戀愛' => '不確定', '網路戀愛' => '很想嘗試看看', '與非基督徒交往' => '完全不能接受', '姊弟戀' => '看神的帶領'] as $q => $a) {
            $this->assertStringContainsString("<dt>{$q}</dt><dd>{$a}</dd>", $html);
        }
        $this->assertStringContainsString("第一行<br />\n&lt;b&gt;第二行&lt;/b&gt;", $html);
        $this->assertStringContainsString('<dt class="visually-hidden">最難忘的原因</dt><dd class="love-text">&lt;i&gt;原因&lt;/i&gt;</dd>', $html);
    }

    public function test_all_choices_required_and_whitelisted(): void
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $this->actingAs($u)->put('/me/love', $this->answers(['cvpast' => '']))->assertSessionHasErrors('cvpast');
        $this->actingAs($u)->put('/me/love', $this->answers(['cvhopeway' => '亂填']))->assertSessionHasErrors('cvhopeway');
        $this->actingAs($u)->put('/me/love', $this->answers(['cvnote' => str_repeat('字', 501)]))->assertSessionHasErrors('cvnote');
        $this->assertNull($u->profile->fresh()->love_history);
        $this->assertSame(0, DB::table('point_transactions')->where('type', 'love')->count());
    }
}
