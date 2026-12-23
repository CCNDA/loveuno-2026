<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileDetailsTest extends TestCase
{
    use RefreshDatabase;

    // 11/30：只有經文、沒有書卷（舊站搬來的），章數是 0 也不能印出「（0）」
    public function test_verse_text_without_book_has_no_zero_reference(): void
    {
        $me = \App\Models\User::factory()->create(['name' => '看的人']);
        \App\Models\Profile::create(['user_id' => $me->id, 'gender' => '男', 'birth_year' => 1990, 'live_place' => '台北市']);
        $o = \App\Models\User::factory()->create(['name' => '只有經文']);
        $p = \App\Models\Profile::create(['user_id' => $o->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);
        $p->forceFill(['verse_text' => '我靠著那加給我力量的，凡事都能做。', 'verse_book' => '', 'verse_chapter' => 0, 'verse_verse' => 0])->save();

        $this->actingAs($me)->get(route('members.show', $o))->assertOk()->assertSee('凡事都能做')->assertDontSee('（0）');
    }

    private function member(string $name = '會員', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    public function test_profile_fields_saved_and_shown(): void
    {
        $u = $this->member('我');
        $this->actingAs($u)->put('/me', $this->profileForm([
            'name' => '我', 'faith' => '基督徒', 'marital' => '未婚', 'children' => '0', 'education' => '大學', 'blood_type' => 'O',
            'height' => 165, 'weight' => 52, 'smoking' => '從來不抽', 'drinking' => '有需要才喝', 'family_planning' => '有',
            'real_name' => '王小明', 'home_phone' => '02-1234-5678',
        ]))->assertRedirect();
        $p = $u->profile->fresh();
        $this->assertSame(['基督徒', '未婚', '0', 165, '王小明'], [$p->faith, $p->marital, $p->children, $p->height, $p->real_name]);

        $other = $this->member('別人');
        $html = $this->actingAs($other)->get("/members/{$u->id}")->assertOk()->getContent();
        foreach (['基督徒', '未婚', '大學', '165 cm', '52 kg', '從來不抽', '有需要才喝'] as $t) {
            $this->assertStringContainsString($t, $html);
        }
        // 真實姓名、住家電話只有管理員看得到
        $this->assertStringNotContainsString('王小明', $html);
        $this->assertStringNotContainsString('1234-5678', $html);
        $this->assertArrayNotHasKey('real_name', $p->toArray());
        $admin = $this->member('管理員', ['is_admin' => true]);
        $this->actingAs($admin)->get("/members/{$u->id}")->assertSee('王小明')->assertSee('02-1234-5678');
    }

    public function test_profile_options_validated(): void
    {
        $u = $this->member();
        $this->actingAs($u)->put('/me', $this->profileForm(['name' => 'x', 'marital' => '已婚', 'blood_type' => 'Z', 'height' => 500, 'home_phone' => 'abc']))
            ->assertSessionHasErrors(['marital', 'blood_type', 'height', 'home_phone']);
    }

    public function test_intro_picks_limited_to_three_and_shown_on_intro_tab(): void
    {
        \Illuminate\Support\Facades\DB::table('bible_verses')->insert(['book' => 24, 'chapter' => 29, 'verse' => 11, 'text' => '耶和華說：我知道我向你們所懷的意念是賜平安的意念，不是降災禍的意念，要叫你們末後有指望。']);
        $u = $this->member('我');
        $this->actingAs($u)->put('/me/intro', $this->introForm(['hobbies' => ['各地旅遊', '看書寫作', '攝影繪畫', '讀經靈修']]))->assertSessionHasErrors(['hobbies' => '興趣最多選 3 種。']);
        $this->actingAs($u)->put('/me/intro', $this->introForm(['hobbies' => ['駭客']]))->assertSessionHasErrors('hobbies.0');
        $this->actingAs($u)->put('/me/intro', $this->introForm([
            'headline' => '愛爬山的老師', 'hobbies' => ['看書寫作', '各地旅遊'], 'sports' => ['登山'], 'languages' => ['中文/普通話', '台語/閩南話'],
            'verse_book' => '耶利米書', 'verse_chapter' => 29, 'verse_verse' => 11, 'verse_text' => '亂打的字不會被存',
        ]))->assertRedirect();
        $this->assertSame(['看書寫作', '各地旅遊'], $u->profile->fresh()->hobbies); // 照選項順序存

        $other = $this->member('別人');
        // 2026-11-16 小鹿驗收第 10 題：「自我介紹」鈕連 ?tab=intro#member-intro，作用中標示要跟著走；內容仍是合一頁
        $intro = $this->actingAs($other)->get("/members/{$u->id}?tab=intro")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#href="[^"]*\?tab=intro\#member-intro"\s*aria-current="page"\s*>自我介紹#u', $intro);
        $this->assertDoesNotMatchRegularExpression('#aria-current="page"\s*>個人資料#u', $intro);
        $this->assertStringContainsString('id="member-intro"', $intro);
        $info = $this->actingAs($other)->get("/members/{$u->id}")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#aria-current="page"\s*>個人資料#u', $info);
        $this->assertDoesNotMatchRegularExpression('#aria-current="page"\s*>自我介紹#u', $info);
        $this->actingAs($other)->get("/members/{$u->id}?tab=intro")->assertOk()
            ->assertSee('愛爬山的老師')->assertSee('耶利米書 29:11')->assertSeeInOrder(['慣用語言', '中文/普通話', '興趣嗜好', '看書寫作', '各地旅遊', '喜愛的運動', '登山']); // 11/11 照設計稿 Profile 的順序；12/23 熊叔叔「排版需要更舒適」改成小膠囊，不再用「｜」分隔（ProfileGroupsTest 驗膠囊）
        $this->actingAs($u)->put('/me/intro', $this->introForm(['verse_book' => '耶利米書']))->assertSessionHasErrors('verse_chapter');
        // 經文自己帶出來（熊叔叔 11/5）：存的是和合本、不是使用者打的字；章節不存在就擋
        $this->assertSame('耶和華說：我知道我向你們所懷的意念是賜平安的意念，不是降災禍的意念，要叫你們末後有指望。', $u->profile->fresh()->verse_text);
        $this->actingAs($u)->put('/me/intro', $this->introForm(['verse_book' => '耶利米書', 'verse_chapter' => 29, 'verse_verse' => 99]))->assertSessionHasErrors('verse_verse');
        $this->actingAs($u)->getJson(route('bible.verse', ['book' => '耶利米書', 'chapter' => 29, 'verse' => 11]))->assertOk()->assertJsonPath('text', $u->profile->fresh()->verse_text);
        $this->actingAs($u)->getJson(route('bible.verse', ['book' => '亂寫書', 'chapter' => 1, 'verse' => 1]))->assertNotFound();
        // 選錯的興趣：錯誤摘要連到整組、欄位旁邊有訊息
        $this->actingAs($u)->put('/me/intro', $this->introForm(['hobbies' => ['駭客']]));
        $this->actingAs($u)->get('/me/intro')->assertSee('href="#hobbies"', false)->assertSee('id="hobbies-error"', false);
    }

    public function test_member_tabs_and_last_seen(): void
    {
        $u = $this->member('我');
        $u->forceFill(['last_login_at' => now()->subDays(3)])->save();
        $u->diaries()->create(['title' => '公開的', 'body' => 'b', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $u->diaries()->create(['title' => '不公開的', 'body' => 'b', 'visibility' => 'private', 'published_on' => now()->toDateString()]);
        $other = $this->member('別人');

        $this->actingAs($other)->get("/members/{$u->id}")->assertSee('最近登入：3 天前')->assertSeeInOrder(['個人資料', '自我介紹', '個人相簿', '心情日記']);
        $this->actingAs($other)->get("/members/{$u->id}?tab=diary")->assertSee('公開的')->assertDontSee('不公開的');
        $this->actingAs($other)->get("/members/{$u->id}?tab=album")->assertOk()->assertSee('個人相簿');
        $this->actingAs($other)->get("/members/{$u->id}?tab=hack")->assertOk(); // 不認得的當成個人資料
        // 沒有個人檔案的會員也看得到分頁
        $bare = User::factory()->create(['name' => '沒檔案']);
        $this->actingAs($other)->get("/members/{$bare->id}")->assertOk()->assertSee('心情日記');
    }

    // 個人化封面 10 選 1（熊叔叔 2026-11-05「更正個人的封面是在這邊指定」）：沒選是第 1 張；選了就換；超出範圍不收
    public function test_cover_preset_picked_in_album_shows_on_profile(): void
    {
        $u = User::factory()->create(['name' => '封面']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);
        $this->actingAs($u)->get("/members/{$u->id}")->assertOk()->assertSee('images/covers/cover-1.svg', false)->assertSee('台北市');
        $this->actingAs($u)->get('/me/album')->assertOk()->assertSee('個人化封面')->assertSee('id="cover-10"', false);
        $this->actingAs($u)->post('/me/cover-preset', ['cover_preset' => 7])->assertRedirect();
        $this->actingAs($u)->get("/members/{$u->id}")->assertSee('images/covers/cover-7.svg', false)->assertSee('以賽亞書 43:4');
        $this->actingAs($u)->post('/me/cover-preset', ['cover_preset' => 11])->assertSessionHasErrors('cover_preset');
        $this->assertSame(7, (int) $u->profile->fresh()->cover_preset);
        $this->actingAs($u)->get('/me/cover')->assertRedirect('/me/album#cover-title'); // 自己上傳封面拿掉了
    }
}
