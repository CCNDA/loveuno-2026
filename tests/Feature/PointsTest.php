<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\Points;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use App\Support\NotEnoughPoints;
use Tests\TestCase;

class PointsTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $profile = [], array $user = []): User
    {
        $u = User::factory()->create($user);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990] + $profile);

        return $u;
    }

    private function balance(User $u): int
    {
        return (int) DB::table('users')->where('id', $u->id)->value('points');
    }

    public function test_daily_login_once_per_day(): void
    {
        $u = $this->member();
        $this->actingAs($u)->get('/');
        $this->actingAs($u)->get('/diaries?mine=1');
        $this->assertSame(1, $this->balance($u));

        $this->travel(1)->days();
        $this->actingAs($u)->get('/');
        $this->assertSame(2, $this->balance($u));
        $this->assertSame(2, DB::table('point_transactions')->where('type', 'daily_login')->count());
    }

    public function test_profile_tasks_award_once(): void
    {
        $u = $this->member();
        $this->actingAs($u)->put('/me', $this->profileForm(['name' => '新朋友', 'live_place' => '台北市', 'job' => '老師']))->assertRedirect();
        $this->actingAs($u)->put('/me', $this->profileForm(['name' => '新朋友', 'live_place' => '台中市', 'job' => '老師']))->assertRedirect();
        // 完成戀愛履歷建檔＝問卷選擇題都答了（熊叔叔 10/29「3A」）
        $love = collect(\App\Support\LoveHistory::QUESTIONS)->map(fn ($q) => $q[1][0])->all();
        $this->actingAs($u)->put('/me/love', $love)->assertRedirect();
        $this->actingAs($u)->put('/center/preferences', ['pref_gender' => '男'])->assertRedirect();

        $types = DB::table('point_transactions')->where('user_id', $u->id)->pluck('amount', 'type')->all();
        $this->assertSame(20, (int) $types['profile']);
        $this->assertSame(10, (int) $types['love']);
        $this->assertSame(10, (int) $types['preferences']);
        $this->assertSame(1 + 20 + 10 + 10 + 10, $this->balance($u)); // 含每日登入、手機認證（factory 預設手機已驗證）
    }

    // 小布 11/13 檢測表 2-03：只設 11/5 補上的條件（婚姻狀態、信仰、身高、體重）也算完成希望對象建檔
    public function test_preferences_task_counts_every_condition(): void
    {
        foreach ([
            ['pref_marital' => '未婚'],
            ['pref_faith' => '基督徒'],
            ['pref_height_min' => 160],
            ['pref_weight_max' => 70],
        ] as $form) {
            $u = $this->member();
            $this->actingAs($u)->put('/center/preferences', $form)->assertRedirect();
            $this->actingAs($u)->put('/center/preferences', $form)->assertRedirect();
            $this->assertSame(
                [10],
                DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'preferences')->pluck('amount')->map(fn ($a) => (int) $a)->all(),
                '只填 ' . array_key_first($form) . ' 要 +10、而且只給一次'
            );
        }
    }

    // 自動存檔（PATCH 單一欄位）走同一條路
    public function test_preferences_autosave_single_field_awards(): void
    {
        $u = $this->member();
        $this->actingAs($u)->patchJson('/center/preferences/fields', ['pref_marital' => '未婚'])->assertOk();
        $this->assertSame(10, (int) DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'preferences')->value('amount'));
    }

    // 什麼都沒設（全部不限）不給
    public function test_preferences_task_not_awarded_when_nothing_set(): void
    {
        $u = $this->member();
        $this->actingAs($u)->put('/center/preferences', [])->assertRedirect();
        $this->assertSame(0, DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'preferences')->count());
    }

    public function test_photo_approval_awards_twenty(): void
    {
        $u = $this->member();
        $u->profile->forceFill(['photo_review_path' => 'x.jpg', 'photo_review_status' => 'pending', 'photo_review_at' => now()])->save(); // 不在 Fillable
        $admin = $this->member([], ['is_admin' => true]);
        $this->actingAs($admin)->post("/admin/photos/{$u->id}", ['decision' => 'approve', 'photo' => 'x.jpg', 'kind' => 'photo'])->assertRedirect();
        $this->assertSame(20, (int) DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'photo')->value('amount'));
    }

    public function test_diary_gives_three_once_a_day(): void
    {
        $u = $this->member();
        foreach (['一', '二'] as $t) {
            $this->actingAs($u)->post('/diaries', ['title' => $t, 'body' => '內容', 'visibility' => 'public']);
        }
        $this->assertSame(1, DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'diary')->count());
        $this->assertSame(1 + 3, $this->balance($u));
    }

    public function test_spend_checks_balance_and_never_goes_negative(): void
    {
        $u = $this->member();
        Points::award($u, 'test', 'x', 5, '測試');
        Points::spend($u, 'gift', 'g1');
        $this->assertSame(2, $this->balance($u));
        try {
            Points::spend($u, 'gift', 'g2');
            $this->fail('應該要丟例外');
        } catch (NotEnoughPoints) {
        }
        $this->assertSame(2, $this->balance($u));
        $this->assertSame(-3, (int) DB::table('point_transactions')->where('ref', 'g1')->value('amount'));
        $this->assertNull(DB::table('point_transactions')->where('ref', 'g2')->first());
    }

    public function test_points_page_shows_tasks_backfills_and_records(): void
    {
        // 以前就填好的人（舊站匯入、示範會員）：第一次打開這頁時補給
        $u = $this->member(['live_place' => '台北市', 'job' => '工程師', 'faith' => '基督徒', 'marital' => '未婚', 'children' => '0',
            'education' => '大學', 'blood_type' => 'O', 'smoking' => '從來不抽', 'drinking' => '從來不喝']);
        $this->actingAs($u)->get('/center/points')->assertOk()
            ->assertSee('我目前的愛諾積點')->assertSee('<strong>31</strong>', false) // 基本資料 20＋手機認證 10＋每日登入 1
            ->assertSeeInOrder(['完成基本資料建檔', '+20', '任務已完成', '完成希望對象建檔', '+10', '立即前往'])
            ->assertSee('送禮物給好友')->assertSee('邀請約會見面');

        $this->actingAs($u)->get('/center/points?tab=records')->assertOk()
            ->assertSeeInOrder(['使用紀錄', '完成基本資料建檔', '+20'])->assertSee('每日登入')->assertSee('總計')
            ->assertSee('<td>31</td>', false); // 最新一筆的總計＝目前餘額
    }

    // ── D-13（熊叔叔 2026-12-12 TG「甲 照這張表做」）──
    private function loginPoints(User $u): int
    {
        return (int) DB::table('point_transactions')->where('user_id', $u->id)->where('type', 'daily_login')->sum('amount');
    }

    private function diaryOf(User $u): \App\Models\Diary
    {
        return $u->diaries()->create(['title' => '今天', 'body' => '內文', 'visibility' => 'public', 'is_prayer' => false, 'published_on' => today()]);
    }

    public function test_daily_login_gives_one_to_three(): void
    {
        config(['loveuno.points_login_fixed' => null]); // 測試預設固定 1 點（phpunit.xml），這裡拿掉才是真的隨機
        $seen = [];
        for ($i = 0; $i < 40; $i++) {
            $u = $this->member();
            Points::daily($u, 'daily_login');
            $seen[$this->balance($u)] = true;
        }
        ksort($seen);
        $this->assertSame([1, 2, 3], array_keys($seen)); // 40 次裡 1、2、3 都會出現，也不會出現別的數字
    }

    public function test_pray_gives_one_up_to_three_a_day_and_not_twice_for_same_diary(): void
    {
        $me = $this->member();
        $this->actingAs($me)->get('/');
        $base = $this->balance($me);
        $others = array_map(fn () => $this->diaryOf($this->member()), range(1, 4));

        $this->actingAs($me)->postJson(route('diaries.pray', $others[0]), ['want' => 'on'])->assertOk();
        $this->actingAs($me)->postJson(route('diaries.pray', $others[0]), ['want' => 'off'])->assertOk();
        $this->actingAs($me)->postJson(route('diaries.pray', $others[0]), ['want' => 'on'])->assertOk();
        $this->assertSame($base + 1, $this->balance($me)); // 取消再按同一篇，當天不重複給

        foreach (array_slice($others, 1) as $d) {
            $this->actingAs($me)->postJson(route('diaries.pray', $d), ['want' => 'on'])->assertOk();
        }
        $this->assertSame($base + 3, $this->balance($me)); // 第 4 篇不給：每天最多 3 次
        $this->assertSame(3, DB::table('point_transactions')->where('user_id', $me->id)->where('type', 'pray')->count());

        $this->travel(1)->days();
        $more = $this->diaryOf($this->member());
        $this->actingAs($me)->postJson(route('diaries.pray', $more), ['want' => 'on'])->assertOk();
        $this->assertSame(4, DB::table('point_transactions')->where('user_id', $me->id)->where('type', 'pray')->count()); // 隔天又可以給
    }

    public function test_comment_gives_one_up_to_three_a_day_but_not_on_own_diary(): void
    {
        $me = $this->member();
        $mine = $this->diaryOf($me);
        $this->actingAs($me)->post(route('diaries.comments.store', $mine), ['body' => '自己留的']);
        $this->assertSame(0, DB::table('point_transactions')->where('user_id', $me->id)->where('type', 'comment')->count());

        $friend = $this->member();
        \App\Models\Friendship::raise($me, $friend, 1);
        $d = $this->diaryOf($friend);
        foreach (range(1, 4) as $i) {
            $this->actingAs($me)->post(route('diaries.comments.store', $d), ['body' => "留言 $i"]);
        }
        $this->assertSame(4, \App\Models\DiaryComment::where('user_id', $me->id)->where('diary_id', $d->id)->count());
        $this->assertSame(3, (int) DB::table('point_transactions')->where('user_id', $me->id)->where('type', 'comment')->sum('amount'));
    }

    public function test_points_page_lists_new_rules(): void
    {
        $u = $this->member();
        $html = $this->actingAs($u)->get(route('center.points'))->assertOk()->getContent();
        $this->assertStringContainsString('+1～3', $html);
        $this->assertStringContainsString('為別人的日記代禱／阿們', $html);
        $this->assertStringContainsString('在別人的日記留言', $html);
        $this->assertStringContainsString('每天最多 3 次', $html);
    }
}
