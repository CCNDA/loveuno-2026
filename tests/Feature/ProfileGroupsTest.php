<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 會員檔案「乙＋合一頁」（熊叔叔 2026-12-19，票 1221054502905594）：個人資料分三小組、每組一個圖示＋速覽膠囊＋經句框；手機仍合一頁
class ProfileGroupsTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $profile = []): User
    {
        $u = User::factory()->create();
        Profile::create(array_merge([
            'user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市', 'faith' => '基督徒',
            'marital' => '未婚', 'job' => '老師', 'drinking' => '不喝', 'intro' => '我喜歡散步和讀經，也喜歡跟朋友聊天。',
        ], $profile));

        return $u;
    }

    public function test_detail_groups_split_rows_into_three_groups_with_icons(): void
    {
        $p = $this->member()->profile;
        $g = $p->detailGroups();
        $this->assertSame(['基本資料', '信仰與工作', '生活習慣'], array_keys($g));
        $this->assertSame('basic', $g['基本資料']['icon']);
        $this->assertSame('faith', $g['信仰與工作']['icon']);
        $this->assertSame('life', $g['生活習慣']['icon']);
        $this->assertArrayHasKey('居住地', $g['基本資料']['rows']);
        $this->assertSame('老師', $g['信仰與工作']['rows']['職業']);
        $this->assertSame('不喝', $g['生活習慣']['rows']['是否喝酒']);
        // 每個有填的欄位都出現、只出現一次
        $all = array_merge(...array_map(fn ($x) => array_keys($x['rows']), array_values($g)));
        $this->assertEqualsCanonicalizing(array_keys($p->detailRows()), $all);
    }

    public function test_empty_group_is_not_listed(): void
    {
        $p = $this->member(['drinking' => '', 'smoking' => '', 'family_planning' => ''])->profile;
        $this->assertArrayNotHasKey('生活習慣', $p->detailGroups());
    }

    public function test_quick_facts_only_filled_in_fixed_order(): void
    {
        $p = $this->member(['marital' => ''])->profile;
        $this->assertSame(['年齡', '居住地', '信仰'], array_keys($p->quickFacts()));
        $this->assertSame('台北市', $p->quickFacts()['居住地']);
    }

    public function test_member_page_shows_pills_group_titles_and_icons(): void
    {
        $u = $this->member();
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringContainsString('aria-label="重點速覽"', $html);
        $this->assertStringContainsString('<span class="visually-hidden">居住地：</span>台北市', $html);
        foreach (['基本資料' => 'basic', '信仰與工作' => 'faith', '生活習慣' => 'life'] as $title => $icon) {
            $this->assertStringContainsString('<span>' . $title . '</span>', $html);
            $this->assertStringContainsString('data-icon="' . $icon . '"', $html);
        }
        // 圖示是裝飾
        $this->assertSame(substr_count($html, 'class="pi-icon"'), substr_count($html, 'class="pi-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"'));
        // 合一頁：個人資料、自我介紹兩張卡同一頁，錨點還在
        $this->assertStringContainsString('id="member-intro"', $html);
        $this->assertStringContainsString('#member-intro', $html);
    }

    public function test_verse_box_shows_text_and_reference_once(): void
    {
        $u = $this->member(['verse_book' => '約翰福音', 'verse_chapter' => 3, 'verse_verse' => 16, 'verse_text' => '神愛世人，甚至將他的獨生子賜給他們。']);
        $html = $this->actingAs($u)->get(route('members.show', ['user' => $u, 'tab' => 'intro']))->assertOk()->getContent();
        $this->assertStringContainsString('class="verse-card"', $html);
        $this->assertStringContainsString('data-icon="verse"', $html);
        $this->assertStringContainsString('<figcaption>約翰福音 3:16</figcaption>', $html);
        $this->assertSame(1, substr_count($html, '神愛世人，甚至將他的獨生子賜給他們。'));
        $this->assertSame(1, substr_count($html, '最愛的經句'));
    }

    public function test_legacy_verse_without_book_has_no_caption(): void
    {
        $u = $this->member(['verse_book' => '', 'verse_text' => '凡勞苦擔重擔的人可以到我這裡來。']);
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringContainsString('凡勞苦擔重擔的人可以到我這裡來。', $html);
        $this->assertStringNotContainsString('<figcaption>', $html);
    }

    public function test_no_verse_no_box(): void
    {
        $u = $this->member();
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringNotContainsString('class="verse-card"', $html);
    }

    public function test_empty_profile_message_still_shown(): void
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '', 'intro' => '我喜歡散步和讀經，也喜歡跟朋友聊天。']);
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringContainsString('這位會員還沒有填個人資料。', $html);
        $this->assertStringNotContainsString('重點速覽', $html);
    }

    public function test_values_are_escaped(): void
    {
        $u = $this->member(['live_place' => '<b>台北</b>', 'job' => '<script>x</script>']);
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;b&gt;台北&lt;/b&gt;', $html);
    }

    // 12/23 熊叔叔「排版需要更舒適的呈現方式」：每組一張小卡、標籤在上值在下；長值跨欄；自我介紹段落＋小膠囊
    public function test_comfortable_layout_markup(): void
    {
        $u = $this->member(['church' => '台中恩典浸信會', 'church_visible' => true, 'hobbies' => ['音樂欣賞', '戶外活動'], 'languages' => ['國語'], 'hope' => '真誠、愛主、願意溝通。']);
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, '<dl class="pf-grid">'));
        $this->assertStringContainsString('<div class="pf-item is-wide"><dt>教會</dt><dd>台中恩典浸信會</dd></div>', $html);
        $this->assertStringContainsString('<div class="pf-item"><dt>職業</dt><dd>老師</dd></div>', $html);
        $this->assertStringContainsString('<h3 class="intro-label" id="intro-about">簡介</h3><p class="prose">', $html);
        $this->assertStringContainsString('<li class="pf-tag">音樂欣賞</li><li class="pf-tag">戶外活動</li>', $html);
        $this->assertStringContainsString('<h3 class="intro-label" id="intro-hope">期待認識的人</h3><p class="prose">真誠、愛主、願意溝通。</p>', $html);
        $this->assertStringNotContainsString('id="intro-sports"', $html); // 沒填的不列
        $intro = substr($html, strpos($html, 'id="member-intro"'));
        $this->assertStringNotContainsString('<dl class="profile-list">', $intro); // 戀愛履歷沒填，自我介紹卡不再用左右兩欄清單
    }

    // 小布 12/23：舊站只有經文、沒有書卷也沒有其他自我介紹 → 有經句框，不可同時說「還沒有寫自我介紹」
    public function test_verse_text_only_counts_as_introduction(): void
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'verse_book' => '', 'verse_text' => '凡勞苦擔重擔的人可以到我這裡來。']);
        $this->assertTrue($u->profile->hasIntroduction());
        $html = $this->actingAs($u)->get(route('members.show', $u))->assertOk()->getContent();
        $this->assertStringContainsString('class="verse-card"', $html);
        $this->assertStringNotContainsString('這位會員還沒有寫自我介紹。', $html);
    }

    // 小布 12/23：color-mix() 前要有固定色退路
    public function test_color_mix_backgrounds_have_fallback(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        foreach (['.pf-group {', '.verse-card {', '.pf-tag {'] as $sel) {
            $rule = substr($css, strpos($css, "\n" . $sel), 400);
            $rule = substr($rule, 0, strpos($rule, '}'));
            $this->assertMatchesRegularExpression('/background: #[0-9a-f]{6}; background: color-mix\(/', $rule, $sel);
        }
    }
}
