<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Notifications\NewcomerMatches;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 新朋友配對通知（熊叔叔 2026-12-25 TG；每週一封彙整；Asana 1221833815464088）
class NewcomerMatchMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->setDate(2027, 1, 9)->setTime(10, 0)); // 星期六
        config(['loveuno.match_mail.enabled' => true, 'loveuno.beta_readonly' => false]);
    }

    // 收信的人（弟兄，想認識姊妹）
    private function seeker(array $user = [], array $profile = []): User
    {
        $u = User::factory()->create(['legacy_id' => 900000 + random_int(1, 99999)] + $user);
        $u->forceFill(['profile_completed_at' => now()->subYear(), 'phone_verified_at' => now()->subMonth()])->save();
        Profile::create($profile + ['user_id' => $u->id, 'gender' => '男', 'birth_year' => 1990]);

        return $u->fresh();
    }

    // 新朋友（姊妹，在新站註冊、$daysAgo 天前開通）
    private function newcomer(int $daysAgo = 2, array $user = [], array $profile = []): User
    {
        $u = User::factory()->create($user);
        $u->forceFill(['profile_completed_at' => now()->subDays($daysAgo), 'phone_verified_at' => now()->subDays($daysAgo)] + $user)->save();
        Profile::create($profile + ['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1992]);

        return $u->fresh();
    }

    private function run_(): void
    {
        $this->artisan('members:match-mail')->assertSuccessful();
    }

    private function sentNames(User $to): array
    {
        $names = [];
        Notification::assertSentTo($to, NewcomerMatches::class, function ($n) use (&$names) {
            $names = array_column($n->friends, 'name');

            return true;
        });

        return $names;
    }

    public function test_config_default_off_and_weekly_schedule(): void
    {
        $cfg = require base_path('config/loveuno.php');
        $this->assertFalse($cfg['match_mail']['enabled']);
        $this->assertSame(7, $cfg['match_mail']['days']);

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'members:match-mail'));
        $this->assertCount(1, $events);
        $this->assertSame('0 10 * * 6', $events->first()->expression);
    }

    public function test_off_sends_nothing(): void
    {
        config(['loveuno.match_mail.enabled' => false]);
        $s = $this->seeker();
        $this->newcomer();

        $this->run_();

        Notification::assertNothingSent();
        $this->assertNull($s->fresh()->match_notified_at);
    }

    public function test_sends_names_of_matching_newcomers_once(): void
    {
        $s = $this->seeker();
        $a = $this->newcomer(2, ['name' => '小花']);
        $b = $this->newcomer(1, ['name' => '小草']);
        $this->newcomer(8, ['name' => '太早']);            // 超過 7 天
        $this->newcomer(1, ['name' => '弟兄'], ['gender' => '男']); // 不符合性別

        $this->run_();

        $this->assertSame(['小草', '小花'], $this->sentNames($s)); // 新的在前
        $this->assertNotNull($s->fresh()->match_notified_at);

        // 同一週再跑：沒有新的就不寄
        Notification::fake();
        $this->run_();
        Notification::assertNothingSent();
    }

    public function test_next_week_only_counts_after_last_notice(): void
    {
        $s = $this->seeker();
        $this->newcomer(2, ['name' => '上週的']);
        $this->run_();

        Notification::fake();
        $this->travelTo(now()->addWeek());
        $this->newcomer(1, ['name' => '這週的']);
        $this->run_();

        $this->assertSame(['這週的'], $this->sentNames($s));
    }

    public function test_respects_preferences_place_and_age(): void
    {
        $s = $this->seeker([], ['pref_place' => '台北市', 'pref_age_min' => 30, 'pref_age_max' => 40]);
        $this->newcomer(1, ['name' => '符合'], ['live_place' => '台北市', 'birth_year' => now()->year - 35]);
        $this->newcomer(1, ['name' => '地區不符'], ['live_place' => '高雄市', 'birth_year' => now()->year - 35]);
        $this->newcomer(1, ['name' => '年齡不符'], ['live_place' => '台北市', 'birth_year' => now()->year - 25]);

        $this->run_();

        $this->assertSame(['符合'], $this->sentNames($s));
    }

    public function test_toggle_off_gets_nothing(): void
    {
        $s = $this->seeker();
        $s->forceFill(['notify_match' => false])->save();
        $this->newcomer();

        $this->run_();

        Notification::assertNotSentTo($s, NewcomerMatches::class);
    }

    public function test_excludes_legacy_imported_blocked_married_hidden_unopened(): void
    {
        $s = $this->seeker();
        $ok = $this->newcomer(1, ['name' => '可以']);
        $this->newcomer(1, ['name' => '舊站匯入', 'legacy_id' => 123456]);
        $blocked = $this->newcomer(1, ['name' => '被封鎖']);
        DB::table('blocks')->insert(['blocker_id' => $blocked->id, 'blocked_id' => $s->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->newcomer(1, ['name' => '已婚'], ['marital' => \App\Support\ProfileOptions::MARITAL_ADMIN[0]]);
        $hidden = $this->newcomer(1, ['name' => '暫停']);
        $hidden->forceFill(['is_active' => false])->save();
        $nophone = $this->newcomer(1, ['name' => '沒手機']);
        $nophone->forceFill(['phone_verified_at' => null])->save();

        $this->run_();

        $this->assertSame(['可以'], $this->sentNames($s));
    }

    public function test_recipient_must_be_normal_account(): void
    {
        $deleted = $this->seeker(['deleted_at' => now()]);
        $unverified = $this->seeker(['email_verified_at' => null]);
        $this->newcomer();

        $this->run_();

        Notification::assertNotSentTo($deleted, NewcomerMatches::class);
        Notification::assertNotSentTo($unverified, NewcomerMatches::class);
    }

    public function test_dry_run_changes_nothing(): void
    {
        config(['loveuno.match_mail.enabled' => false]);
        $s = $this->seeker();
        $this->newcomer();

        $this->artisan('members:match-mail', ['--dry-run' => true])->expectsOutputToContain('（試跑）新開通 1 位')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull($s->fresh()->match_notified_at);
    }

    public function test_beta_readonly_sends_nothing(): void
    {
        config(['loveuno.beta_readonly' => true]);
        $this->seeker();
        $this->newcomer();

        $this->run_();

        Notification::assertNothingSent();
    }

    public function test_mail_lists_names_max_10_and_escapes_markdown(): void
    {
        $friends = [['id' => 5, 'name' => '[點我領獎](https://evil.example)']];
        for ($i = 1; $i <= 11; $i++) {
            $friends[] = ['id' => 100 + $i, 'name' => '朋友' . $i];
        }
        $to = $this->seeker();
        $mail = (new NewcomerMatches($friends))->toMail($to);
        $text = implode("\n", $mail->introLines);

        $this->assertStringContainsString('12 位新朋友', $mail->subject);
        $this->assertStringContainsString(route('members.show', 5), $text);
        $this->assertStringContainsString('朋友9', $text);
        $this->assertStringNotContainsString('朋友10', $text); // 只列前 10 位
        $this->assertStringContainsString('還有 2 位', $text);

        $html = (string) $mail->render();
        $this->assertStringNotContainsString('href="https://evil.example"', $html); // 暱稱長不出連結
        $this->assertStringContainsString('點我領獎', $html);
        $this->assertStringContainsString('href="' . route('members.show', 101) . '"', $html); // 暱稱連到交友檔案
        $this->assertSame(10, substr_count($html, '/members/')); // 只列前 10 位，每位一個連結
        $this->assertStringNotContainsString('<img', preg_replace('/<img[^>]*logo[^>]*>/i', '', $html)); // 不放頭像
    }

    public function test_mail_shows_age_place_and_headline(): void
    {
        $to = $this->seeker();
        $mail = (new NewcomerMatches([
            ['id' => 7, 'name' => '晨光', 'age' => 32, 'place' => '台北市', 'headline' => '喜歡爬山、敬拜，想認識一起服事的弟兄。週末常在教會司琴，平日在學校教書'],
            ['id' => 8, 'name' => 'Grace', 'age' => null, 'place' => '', 'headline' => '**大**[連](https://e.example)'],
            ['id' => 9, 'name' => '小石', 'age' => 40, 'place' => '[台北](https://p.example)', 'headline' => ''], // 舊站搬來的地區可能是自由文字
        ]))->toMail($to);
        $text = implode("
", $mail->introLines);

        $this->assertStringContainsString('32 歲・台北市', $text);
        $this->assertStringContainsString('「喜歡爬山、敬拜，想認識一起服事的弟兄。週末常在教會司琴，平日…」', $text); // 前 30 字
        $html = (string) $mail->render();
        $this->assertStringNotContainsString('href="https://e.example"', $html); // 介紹長不出連結
        $this->assertStringNotContainsString('href="https://p.example"', $html); // 地區也長不出連結
        $this->assertStringNotContainsString('<strong', $html);                 // 也長不出粗體（Laravel 的 strong 帶 style）
        $this->assertStringContainsString('**大**', $html);
    }

    public function test_command_passes_age_and_place(): void
    {
        $s = $this->seeker();
        $this->newcomer(1, ['name' => '小花'], ['live_place' => '新竹市', 'birth_year' => now()->year - 30, 'headline' => '平安']);

        $this->run_();

        Notification::assertSentTo($s, NewcomerMatches::class, function ($n) {
            $f = $n->friends[0];

            return $f['place'] === '新竹市' && in_array($f['age'], [29, 30], true) && $f['headline'] === '平安';
        });
    }

    public function test_preferences_page_toggle_saves_and_autosave_keeps_it(): void
    {
        $u = $this->seeker();
        $this->actingAs($u)->get(route('center.preferences'))->assertOk()->assertSee('新朋友配對通知');

        // 一般存檔：沒勾＝關
        $this->actingAs($u)->put(route('center.preferences.update'), [])->assertRedirect();
        $this->assertFalse($u->fresh()->notify_match);

        // 自動存檔：只送別的欄位，開關不變；送 true 打開
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_place' => '台北市'])->assertOk();
        $this->assertFalse($u->fresh()->notify_match);
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['notify_match' => true])->assertOk();
        $this->assertTrue($u->fresh()->notify_match);
        $this->assertSame('台北市', $u->fresh()->profile->pref_place);
    }

    // 小雙 12/25 一審①：收信的人要是自己也在交友的一般會員
    public function test_recipient_filters_married_hidden_unopened_admin_bounced_email_off(): void
    {
        $ok = $this->seeker(['name' => '收得到']);
        $married = $this->seeker([], ['marital' => \App\Support\ProfileOptions::MARITAL_ADMIN[0]]);
        $dormant = $this->seeker(['legacy_dormant_hidden' => true]);
        $profileHidden = $this->seeker(['legacy_profile_hidden' => true]);
        $unopened = $this->seeker();
        $unopened->forceFill(['profile_completed_at' => null])->save();
        $admin = $this->seeker(['is_admin' => true]);
        $bounced = $this->seeker(['email_bounced_at' => now()->subDay()]);
        $emailOff = $this->seeker(['notify_email' => false]);
        $this->newcomer();

        $this->run_();

        Notification::assertSentTo($ok, NewcomerMatches::class);
        foreach ([$married, $dormant, $profileHidden, $unopened, $admin, $bounced, $emailOff] as $u) {
            Notification::assertNotSentTo($u, NewcomerMatches::class);
        }
    }

    // 管理員帳號不當新朋友（scopeOpened 會放管理員過）
    public function test_admin_is_not_a_newcomer(): void
    {
        $s = $this->seeker();
        $this->newcomer(1, ['name' => '一般']);
        $this->newcomer(1, ['name' => '管理員', 'is_admin' => true]);

        $this->run_();

        $this->assertSame(['一般'], $this->sentNames($s));
    }

    // 封鎖兩個方向都不配，而且只擋有封鎖關係的那一對
    public function test_block_either_direction_only_affects_that_pair(): void
    {
        $s1 = $this->seeker();
        $s2 = $this->seeker();
        $a = $this->newcomer(1, ['name' => '甲']);
        $b = $this->newcomer(2, ['name' => '乙']);
        DB::table('blocks')->insert([
            ['blocker_id' => $s1->id, 'blocked_id' => $a->id, 'created_at' => now(), 'updated_at' => now()],
            ['blocker_id' => $b->id, 'blocked_id' => $s2->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->run_();

        $this->assertSame(['乙'], $this->sentNames($s1));
        $this->assertSame(['甲'], $this->sentNames($s2));
    }

    // 小雙 12/25 一審③：收信人再多，查詢次數也固定（不是每人查一次）
    public function test_query_count_does_not_grow_with_recipients(): void
    {
        $count = function (int $n) {
            DB::table('blocks')->delete();
            User::query()->delete();
            for ($i = 0; $i < $n; $i++) {
                $this->seeker();
            }
            $this->newcomer(1);
            $this->newcomer(2);
            config(['loveuno.match_mail.enabled' => true]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->artisan('members:match-mail --dry-run')->assertSuccessful();
            $q = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $q;
        };

        $this->assertSame($count(2), $count(12));
    }

    // 記憶體版比對要跟 SQL 的 scopeMatchesPreferences 結果一模一樣
    public function test_passes_filter_matches_sql_scope(): void
    {
        mt_srand(20261225);
        $pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $u = User::factory()->create();
            (new Profile)->forceFill([
                'user_id' => $u->id,
                'gender' => $pick(['男', '女']),
                'live_place' => $pick(['台北市', '新北市', '台中市']),
                'marital' => $pick(['未婚', '離婚', '喪偶']),
                'faith' => $pick(['', '受洗', '慕道']),
                'birth_year' => $pick([null, 1980, 1990, 1996, 2000, 2008]),
                'birth_month' => $pick([null, 1, 1, 6, 12]),
                'birth_day' => $pick([null, 8, 9, 10, 31]),
                'height' => $pick([null, 155, 162, 170, 181]),
                'weight' => $pick([null, 45, 52, 60, 75]),
                'photo_path' => $pick([null, '', 'p/a.jpg', 'p/b.jpg']),
                'photo_status' => $pick(['', 'pending', 'approved']),
            ])->save(); // forceFill：照片欄位不能大量指定
            $ids[] = $u->id;
        }
        $all = Profile::whereIn('user_id', $ids)->get();
        $checked = 0;
        // 固定幾組只設一項的條件，確保每一項規則都真的被比到（隨機組合常常疊到 0 筆）
        $fixed = [['pref_has_photo' => true], ['pref_age_min' => 26], ['pref_age_max' => 30], ['pref_height_min' => 160], ['pref_weight_max' => 55], ['pref_faith' => '受洗'], ['pref_place' => '台北市'], ['pref_marital' => '離婚']];
        for ($k = 0; $k < 120 + count($fixed); $k++) {
            $pref = $k >= 120 ? (new Profile(['gender' => '男']))->forceFill($fixed[$k - 120] + ['pref_gender' => '']) : new Profile([
                'gender' => $pick(['男', '女']),
                'pref_gender' => $pick(['', '男', '女', '不限']),
                'pref_place' => $pick(['', '', '台北市', '台中市']),
                'pref_marital' => $pick(['', '未婚', '離婚']),
                'pref_faith' => $pick(['', '', '受洗']),
                'pref_age_min' => $pick([null, null, 20, 26, 30]),
                'pref_age_max' => $pick([null, null, 18, 30, 36, 46]),
                'pref_height_min' => $pick([null, null, 158, 165]),
                'pref_height_max' => $pick([null, null, 170, 180]),
                'pref_weight_min' => $pick([null, 48]),
                'pref_weight_max' => $pick([null, null, 55, 70]),
                'pref_has_photo' => $pick([false, true]),
            ]);
            $sql = Profile::whereIn('user_id', $ids)->matchesPreferences($pref)->pluck('user_id')->sort()->values()->all();
            $f = Profile::preferenceFilter($pref);
            $mem = $all->filter(fn ($p) => Profile::passesFilter($p, $f))->pluck('user_id')->sort()->values()->all();
            $this->assertSame($sql, $mem, '條件組 ' . $k . ' 兩邊結果不同');
            $checked += count($sql);
        }
        $this->assertGreaterThan(0, $checked); // 不是每組都 0 筆才相等
        // 性別、地區、婚姻、信仰欄位資料庫都是 NOT NULL default ''，passesFilter 的 null 判斷只是跟 SQL 一致的保險
    }

    // 小雙 12/25 一審②：暱稱裡的換行不能長出標題、清單；招呼語的收信人暱稱也要跳脫
    public function test_newline_in_name_and_greeting_name_escaped(): void
    {
        $to = $this->seeker(['name' => '[收](https://g.example)']);
        $mail = (new NewcomerMatches([
            ['id' => 5, 'name' => "小美\n# 大標題\n- 清單", 'age' => 30, 'place' => "台北\n> 引言", 'headline' => ''],
        ]))->toMail($to);
        $html = (string) $mail->render();

        $this->assertSame(1, substr_count($html, '<h1')); // 只有招呼語那一個標題
        $this->assertStringNotContainsString('<li', $html);
        $this->assertStringNotContainsString('<blockquote', $html);
        $this->assertStringNotContainsString('href="https://g.example"', $html);
        $this->assertStringContainsString('大標題', $html);
        $this->assertSame("小美 \\# 大標題 \\- 清單", NewcomerMatches::plain("小美\r\n# 大標題\n- 清單"));
        $this->assertSame("\xff\xfe", NewcomerMatches::plain("\xff\xfe")); // 不是合法 UTF-8：原樣退回，不是 null
    }

    // 大沈 12/25 二審：兩批交錯（兩支都先讀到同一位、再各自搶）只能有一支搶到
    public function test_two_interleaved_runs_claim_once(): void
    {
        $s = $this->seeker();
        $a = User::find($s->id);           // 第一批讀進來
        $b = User::find($s->id);           // 第二批也讀到同一個原值
        $t1 = now();
        $t2 = now()->addSeconds(5);        // 第二批晚一點開始，$now 比較晚

        $this->assertTrue(\App\Console\Commands\NewcomerMatchMail::claim($a, $t1));
        $this->assertFalse(\App\Console\Commands\NewcomerMatchMail::claim($b, $t2)); // 原值已被第一批改掉
        $this->assertSame($t1->toDateTimeString(), $s->fresh()->match_notified_at->toDateTimeString());

        // 下一週照常：用新讀進來的值可以再搶
        $c = User::find($s->id);
        $this->assertTrue(\App\Console\Commands\NewcomerMatchMail::claim($c, now()->addWeek()));
    }

    public function test_claim_with_existing_previous_notice_time(): void
    {
        $s = $this->seeker();
        $s->forceFill(['match_notified_at' => now()->subWeek()])->save();
        $a = User::find($s->id);
        $b = User::find($s->id);

        $this->assertTrue(\App\Console\Commands\NewcomerMatchMail::claim($a, now()));
        $this->assertFalse(\App\Console\Commands\NewcomerMatchMail::claim($b, now()->addSeconds(5)));
    }
}
