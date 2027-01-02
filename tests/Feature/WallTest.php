<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WallTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender = '女', ?int $year = 1990, string $place = '台北市'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => $year, 'live_place' => $place]);

        return $u;
    }

    // 熊叔叔 11/30：好友推薦旁「認識更多」連到認識朋友頁
    public function test_suggest_has_more_link_to_members(): void
    {
        $me = $this->member('我');
        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $start = strpos($html, 'id="suggest-title"');
        $this->assertNotFalse($start);
        $this->assertStringContainsString('class="suggest-more" href="' . route('members.index') . '">認識更多', substr($html, $start, 400));
    }

    public function test_guest_sees_intro_member_sees_wall(): void
    {
        $this->get('/')->assertOk()->assertSee('基督徒的交友平台')->assertDontSee('好友推薦');
        $me = $this->member('我');
        $other = $this->member('別人');
        $other->diaries()->create(['title' => '牆上的日記', 'body' => '內容', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->actingAs($me)->get('/')->assertOk()->assertSee('好友推薦')->assertSee('牆上的日記')->assertSee('別人');
    }

    public function test_wall_hides_private_others_and_blocked(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        $bad = $this->member('壞人');
        $other->diaries()->create(['title' => '別人的私密', 'body' => 'x', 'visibility' => 'private', 'published_on' => now()->toDateString()]);
        $bad->diaries()->create(['title' => '壞人的日記', 'body' => 'x', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->actingAs($me)->post("/members/{$bad->id}/block");
        $this->actingAs($me)->get('/')->assertDontSee('別人的私密')->assertDontSee('壞人的日記')->assertDontSee("/members/{$bad->id}\"", false); // 封鎖後的提示會寫「已封鎖 壞人」，所以改看有沒有連到他的檔案
    }

    public function test_suggestions_follow_preferences(): void
    {
        $me = $this->member('我', '男', 1990, '台北市');
        $me->profile->forceFill(['pref_gender' => '女', 'pref_place' => '台中市', 'pref_age_min' => 30, 'pref_age_max' => 40])->save();
        $now = (int) now()->format('Y');
        $this->member('符合的姊妹', '女', $now - 35, '台中市');
        $this->member('太年輕', '女', $now - 25, '台中市');
        $this->member('別的城市', '女', $now - 35, '高雄市');
        $this->member('弟兄', '男', $now - 35, '台中市');

        $this->actingAs($me)->get('/')->assertSee('符合的姊妹')->assertDontSee('太年輕')->assertDontSee('別的城市')->assertDontSee('>弟兄<', false);
    }

    // 首頁推薦的年齡跟認識朋友一樣照實際年齡（熊叔叔 12/1：不要 5 歲一格）：條件 31～31 歲只出現 31 歲的
    public function test_suggestions_use_exact_age_like_member_list(): void
    {
        $me = $this->member('我', '男', 1990, '台北市');
        $me->profile->forceFill(['pref_age_min' => 31, 'pref_age_max' => 31])->save();
        $now = (int) now()->format('Y');
        $this->member('三十一歲', '女', $now - 31);
        $this->member('三十三歲', '女', $now - 33);
        $this->member('三十歲', '女', $now - 30);
        $this->actingAs($me)->get('/')->assertSee('三十一歲')->assertDontSee('三十三歲')->assertDontSee('三十歲');
    }

    public function test_suggestions_exclude_too_old_blockers_unverified_and_self(): void
    {
        $me = $this->member('我', '男', 1990, '台北市');
        $me->profile->forceFill(['pref_age_max' => 40])->save();
        $now = (int) now()->format('Y');
        $this->member('年紀太大', '女', $now - 50);
        $blocker = $this->member('封鎖我的人', '女', $now - 30);
        $this->actingAs($blocker)->post("/members/{$me->id}/block");
        $pending = User::factory()->unverified()->create(['name' => '還沒驗證']);
        Profile::create(['user_id' => $pending->id, 'gender' => '女', 'birth_year' => $now - 30]);
        $this->member('剛好', '女', $now - 40);

        $html = $this->actingAs($me)->get('/')->getContent();
        $this->assertStringContainsString('剛好', $html);
        foreach (['年紀太大', '封鎖我的人', '還沒驗證'] as $name) {
            $this->assertStringNotContainsString($name, $html, $name);
        }
        $this->assertStringNotContainsString('class="suggest-name">我<', $html);
    }

    // 已婚（見證通過的夫妻）不出現在好友推薦、歡迎新朋友；認識朋友 11/2 就排除了（熊叔叔 11/12 TG 乙）
    public function test_married_members_not_suggested_or_welcomed(): void
    {
        $me = $this->member('我', '男', 1990, '台北市');
        $me->profile->forceFill(['preferences_saved_at' => now()])->save(); // 認識朋友要先存過交友條件才列人
        $now = (int) now()->format('Y');
        $this->member('單身姊妹', '女', $now - 30);
        $this->member('已婚姊妹', '女', $now - 30)->profile->forceFill(['marital' => '已婚'])->save();
        $this->member('離婚姊妹', '女', $now - 30)->profile->forceFill(['marital' => '離婚'])->save();

        $html = $this->actingAs($me)->get('/')->assertOk()->assertSee('好友推薦')->assertSee('歡迎新朋友')->getContent();
        $this->assertStringContainsString('單身姊妹', $html);
        $this->assertStringContainsString('離婚姊妹', $html); // 只有「已婚」要藏，離婚、喪偶照常
        $this->assertStringNotContainsString('已婚姊妹', $html);
        $this->actingAs($me)->get('/members')->assertSee('單身姊妹')->assertDontSee('已婚姊妹');
    }

    public function test_unverified_member_goes_to_verify_page_not_wall(): void
    {
        $pending = User::factory()->unverified()->create();
        $this->actingAs($pending)->get('/')->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertOk()->assertSee('請到信箱收驗證信')->assertDontSee('歡迎回來')->assertSee('改用另一個信箱');
    }

    // ── 動態牆：心情日記＋代禱事項、全部人／只看朋友、非朋友不能留言（熊叔叔 2026-11-05 TG）──

    private function writeDiary(User $u, string $title, bool $prayer): \App\Models\Diary
    {
        return $u->diaries()->create(['title' => $title, 'body' => '內容', 'visibility' => 'public', 'is_prayer' => $prayer, 'published_on' => now()->toDateString()]);
    }

    public function test_wall_shows_both_kinds_with_labels_and_kind_filter(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        $this->writeDiary($other, '今天的心情', false);
        $this->writeDiary($other, '請為我禱告', true);

        $this->actingAs($me)->get('/')->assertOk()->assertSee('心情日記牆')
            ->assertSee('今天的心情')->assertSee('請為我禱告')
            ->assertSee('<span class="tag tag-diary">心情日記</span>', false)
            ->assertSee('<span class="tag tag-prayer">代禱事項</span>', false);
        $this->actingAs($me)->get('/?kind=diary')->assertSee('今天的心情')->assertDontSee('請為我禱告');
        $this->actingAs($me)->get('/?kind=prayer')->assertSee('請為我禱告')->assertDontSee('今天的心情');
        $this->actingAs($me)->get('/?kind=<script>')->assertOk()->assertSee('今天的心情')->assertSee('請為我禱告'); // 亂填當全部
    }

    public function test_wall_friends_scope_shows_friends_and_me_only(): void
    {
        $me = $this->member('我');
        $friend = $this->member('朋友');
        $stranger = $this->member('路人');
        \App\Models\Friendship::raise($me, $friend, 1);
        $this->writeDiary($me, '我自己的', false);
        $this->writeDiary($friend, '朋友寫的', false);
        $this->writeDiary($stranger, '路人寫的', false);

        $this->actingAs($me)->get('/')->assertSee('路人寫的');
        $this->actingAs($me)->get('/?scope=friends')->assertSee('朋友寫的')->assertSee('我自己的')->assertDontSee('路人寫的');
        $this->actingAs($me)->get('/?scope=friends&kind=prayer')->assertSee('朋友們還沒有代禱事項');
    }

    // 11/5 原本只有代禱事項能按；熊叔叔 11/24 甲「心情日記也加回阿們」：心情日記是「阿們」、代禱事項是「為你禱告」
    public function test_pray_button_on_prayer_requests_and_amen_on_mood_diaries(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        $diary = $this->writeDiary($other, '今天的心情', false);
        $prayer = $this->writeDiary($other, '請為我禱告', true);

        $page = $this->actingAs($me)->get('/')->getContent();
        $this->assertStringContainsString(route('diaries.pray', $prayer), $page);
        $this->assertStringContainsString(route('diaries.pray', $diary), $page);
        $this->assertStringContainsString('<span>阿們</span>', $page);
        $this->assertStringContainsString('<span>為你禱告</span>', $page);
        $this->actingAs($me)->post(route('diaries.pray', $diary), ['from' => 'wall'])->assertRedirect();
        $this->actingAs($me)->post(route('diaries.pray', $prayer), ['from' => 'wall'])->assertRedirect();
        $this->assertSame([1, 1], [$diary->prayers()->count(), $prayer->prayers()->count()]);
    }

    public function test_only_friends_and_author_can_comment(): void
    {
        $author = $this->member('作者');
        $friend = $this->member('朋友');
        $stranger = $this->member('路人');
        \App\Models\Friendship::raise($author, $friend, 1);
        $d = $this->writeDiary($author, '今天的心情', false);

        // 路人：伺服器擋、畫面沒有留言框
        $this->actingAs($stranger)->post(route('diaries.comments.store', $d), ['body' => '路人留言', 'from' => 'show'])
            ->assertRedirect()->assertSessionHas('status', '只有作者的朋友可以留言。');
        $this->assertSame(0, $d->comments()->count());
        $this->actingAs($stranger)->get(route('diaries.show', $d))->assertSee('成為 作者 的朋友以後才能留言')
            ->assertDontSee('action="' . route('diaries.comments.store', $d) . '"', false);
        $this->actingAs($stranger)->get('/')->assertSee('成為 作者 的朋友以後才能留言');

        // 朋友、作者本人可以
        $this->actingAs($friend)->post(route('diaries.comments.store', $d), ['body' => '朋友留言', 'from' => 'show'])->assertRedirect();
        $this->actingAs($author)->post(route('diaries.comments.store', $d), ['body' => '作者回覆', 'from' => 'show'])->assertRedirect();
        $this->assertSame(['朋友留言', '作者回覆'], $d->comments()->orderBy('id')->pluck('body')->all());
        $this->actingAs($friend)->get('/')->assertSee('action="' . route('diaries.comments.store', $d) . '"', false);
    }

    public function test_wall_actions_keep_filters_and_ignore_bad_values(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        \App\Models\Friendship::raise($me, $other, 1);
        $p = $this->writeDiary($other, '請為我禱告', true);

        $this->actingAs($me)->post(route('diaries.pray', $p), ['from' => 'wall', 'wall_scope' => 'friends', 'wall_kind' => 'prayer'])
            ->assertRedirect(rtrim(route('home'), '/') . '/?scope=friends&kind=prayer#d' . $p->id);
        $this->actingAs($me)->post(route('diaries.comments.store', $p), ['body' => '加油', 'from' => 'wall', 'wall_scope' => 'x', 'wall_kind' => 'https://evil.example'])
            ->assertRedirect(rtrim(route('home'), '/') . '/#d' . $p->id);
        $this->actingAs($me)->get('/?scope=friends&kind=prayer')
            ->assertSee('<input type="hidden" name="wall_scope" value="friends">', false)
            ->assertSee('<input type="hidden" name="wall_kind" value="prayer">', false);
    }

    public function test_write_prayer_button_prechecks_prayer(): void
    {
        $me = $this->member('我');
        $page = $this->actingAs($me)->get(route('diaries.create', ['kind' => 'prayer']))->assertSee('寫代禱事項')->getContent();
        // 11/5 照 Figma 改成「類型」下拉：心情日記／需要代禱
        $this->assertStringContainsString('<option value="1" selected>需要代禱</option>', $page);
        $this->assertStringContainsString('<option value="0" selected>心情日記</option>', $this->actingAs($me)->get(route('diaries.create'))->getContent());
        $this->actingAs($me)->get(route('diaries.create'))->assertSee('寫心情日記')->assertDontSee('寫代禱事項');
    }

    // 瀑布流（熊叔叔 2026-11-05「生活日記簿是瀑布流方式，可以一直往下拉」）
    public function test_wall_loads_more_in_batches_of_ten(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        foreach (range(1, 12) as $i) {
            $other->diaries()->create(['title' => '第' . $i . '篇日記', 'body' => '內容', 'visibility' => 'public', 'is_prayer' => false,
                'published_on' => now()->subDays(20 - $i)->toDateString()]);
        }
        $first = $this->actingAs($me)->get('/?kind=diary')->assertOk()->assertSee('第12篇日記')->assertDontSee('第2篇日記')
            ->assertSee('data-wall-more', false)->getContent();
        $this->assertStringContainsString('kind=diary', html_entity_decode($first)); // 下一批保留篩選
        $more = $this->actingAs($me)->get('/?kind=diary&page=2', ['X-Wall-More' => '1'])->assertOk()
            ->assertSee('第2篇日記')->assertSee('第1篇日記')->assertDontSee('第12篇日記')
            ->assertDontSee('好友推薦')->assertSee('已經是最舊的日記了');
        $this->actingAs($me)->get('/?page=2')->assertOk()->assertSee('好友推薦')->assertSee('第1篇日記'); // 沒有 JS：一般的下一頁
    }

    // 寫心情日記對話框（設計稿 235:8504）：首頁有對話框，送出去 diaries.store；類型 1 就是代禱
    public function test_wall_has_write_dialog_and_select_posts_prayer(): void
    {
        $me = $this->member('我');
        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<dialog id="write-dialog"', $html);
        $this->assertStringContainsString('id="w-title"', $html);
        $this->assertSame(3, substr_count($html, 'data-write-dialog='));
        $this->actingAs($me)->post('/diaries', ['title' => '下拉選代禱', 'body' => '請為我禱告', 'is_prayer' => '1', 'visibility' => 'public'])->assertRedirect();
        $this->assertTrue((bool) $me->diaries()->where('title', '下拉選代禱')->value('is_prayer'));
        $this->actingAs($me)->post('/diaries', ['title' => '下拉選心情', 'body' => '今天很好', 'is_prayer' => '0', 'visibility' => 'public'])->assertRedirect();
        $this->assertFalse((bool) $me->diaries()->where('title', '下拉選心情')->value('is_prayer'));
    }

    // 熊叔叔 12/2：心情日記牆卡片的留言預設全部收起來，點「看 N 則留言」才展開、再點「收起留言」（11/6 原本是先露最新 2 則）
    public function test_wall_comments_are_collapsed_by_default_and_can_close_again(): void
    {
        $me = \App\Models\User::factory()->create();
        \App\Models\Profile::create(['user_id' => $me->id, 'gender' => '女', 'birth_year' => 1990]);
        $d = new \App\Models\Diary;
        $d->forceFill(['user_id' => $me->id, 'title' => '留言很多的日記', 'body' => '內容', 'visibility' => 'public', 'published_on' => now()->toDateString()])->save();
        foreach (['第一則', '第二則', '第三則', '第四則'] as $i => $body) {
            $c = new \App\Models\DiaryComment;
            $c->forceFill(['diary_id' => $d->id, 'user_id' => $me->id, 'body' => $body, 'created_at' => now()->subMinutes(10 - $i)])->save();
        }
        $html = $this->actingAs($me)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('更多 2 則留言', $html);
        $this->assertStringNotContainsString('看 4 則留言', $html, '不要另外多一行，開關就是「留言 N」那顆');
        // 「留言 4」那顆本身是開關：指到這張卡片的留言區塊，一開始是收起的
        $this->assertMatchesRegularExpression('/<a class="action-button"[^>]*role="button" data-comments-toggle aria-controls="wall-comments-list-' . $d->id . '" aria-expanded="false"/', $html);
        $this->assertMatchesRegularExpression('/<div id="wall-comments-list-' . $d->id . '" class="comment-all"\s+hidden\s*>/', $html, '預設 hidden（收起來）');
        $i = strpos($html, 'id="wall-comments-list-' . $d->id . '"');
        $more = substr($html, $i, strpos($html, '</ol>', $i) - $i);
        foreach (['第一則', '第二則', '第三則', '第四則'] as $c) {
            $this->assertStringContainsString($c, $more, '全部留言都收在同一個可以開關的區塊裡');
        }
        // 區塊外面沒有露出任何留言
        $this->assertStringNotContainsString('第四則', substr($html, 0, $i) . substr($html, strpos($html, '</ol>', $i)));
    }

    // 熊叔叔 12/2：在心情日記牆卡片上留言成功後，那一張的留言自動展開（看得到自己剛留的），別張還是收起的
    public function test_card_comments_open_after_posting_from_wall(): void
    {
        $me = $this->member('我');
        $other = $this->member('別人');
        $this->befriend($me, $other);
        $a = $this->writeDiary($other, '第一篇', false);
        $b = $this->writeDiary($other, '第二篇', false);
        foreach ([$a, $b] as $d) {
            $c = new \App\Models\DiaryComment(['body' => '原本就有的留言']);
            $c->forceFill(['diary_id' => $d->id, 'user_id' => $other->id])->save();
        }

        $res = $this->actingAs($me)->post(route('diaries.comments.store', $a), ['from' => 'wall', 'body' => '我剛留的'])->assertRedirect();
        $html = $this->actingAs($me)->get($res->headers->get('Location'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/aria-controls="wall-comments-list-' . $a->id . '" aria-expanded="true"/', $html);
        $this->assertMatchesRegularExpression('/<div id="wall-comments-list-' . $a->id . '" class="comment-all"\s*>/', $html, '剛留言的那張不帶 hidden');
        $this->assertStringContainsString('我剛留的', $html);
        $this->assertMatchesRegularExpression('/aria-controls="wall-comments-list-' . $b->id . '" aria-expanded="false"/', $html);
        $this->assertMatchesRegularExpression('/<div id="wall-comments-list-' . $b->id . '" class="comment-all"\s+hidden\s*>/', $html, '別張還是收起的');

        // 再開一次心情日記牆（不是剛留言完）：恢復收起
        $again = $this->actingAs($me)->get('/')->getContent();
        $this->assertMatchesRegularExpression('/aria-controls="wall-comments-list-' . $a->id . '" aria-expanded="false"/', $again);
    }
}
