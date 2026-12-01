<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// 認識朋友的年齡條件照實際年齡（熊叔叔 2026-12-01：「我只有設定50歲怎麼會出現54歲的」「年齡不需要5歲一格…按限制處理」）
class AgeFilterExactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 12)); // 固定「今天」＝2026/6/15，生日過了沒才測得準
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $name, string $gender, int $year, ?int $month = null, ?int $day = null): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => $year, 'birth_month' => $month, 'birth_day' => $day, 'live_place' => '台北市']);

        return $u;
    }

    private function names(User $me): string
    {
        return $this->actingAs($me)->get(route('members.index'))->assertOk()->getContent();
    }

    public function test_max_50_does_not_show_54_and_min_25_does_not_show_24(): void
    {
        $me = $this->member('我', '男', 1980);
        $me->profile->forceFill(['pref_age_min' => 25, 'pref_age_max' => 50])->save();
        $this->member('五十四歲姊妹', '女', 2026 - 54);
        $this->member('五十一歲姊妹', '女', 2026 - 51);
        $this->member('五十歲姊妹', '女', 2026 - 50);
        $this->member('二十五歲姊妹', '女', 2026 - 25);
        $this->member('二十四歲姊妹', '女', 2026 - 24);
        $this->member('二十一歲姊妹', '女', 2026 - 21);

        $html = $this->names($me);

        $this->assertStringContainsString('五十歲姊妹', $html);
        $this->assertStringContainsString('二十五歲姊妹', $html);
        foreach (['五十四歲姊妹', '五十一歲姊妹', '二十四歲姊妹', '二十一歲姊妹'] as $no) {
            $this->assertStringNotContainsString($no, $html, "{$no} 不在 25～50 歲裡，不該出現");
        }
        $this->assertStringContainsString('25～50 歲', $html);
        $this->assertStringNotContainsString('5 歲一格', $html);
    }

    // 篩選用的年齡要跟卡片上顯示的年齡（Profile::age()）是同一個：有填生日的，看今年生日過了沒
    public function test_birthday_decides_the_edge_same_as_displayed_age(): void
    {
        $me = $this->member('我', '男', 1980);
        $me->profile->forceFill(['pref_age_min' => 30, 'pref_age_max' => 40])->save();
        // 上限：1985 年生（今年減出生年＝41）
        $a = $this->member('生日還沒到實際四十', '女', 1985, 12, 1);   // 還沒滿 41 → 40 歲，要出現
        $b = $this->member('生日過了實際四十一', '女', 1985, 3, 1);    // 已滿 41，不出現
        $c = $this->member('沒填生日算四十一', '女', 1985);            // 只有出生年 → 41，不出現
        // 下限：1996 年生（今年減出生年＝30）
        $d = $this->member('生日過了實際三十', '女', 1996, 6, 15);     // 今天生日，滿 30，要出現
        $e = $this->member('生日還沒到實際二十九', '女', 1996, 6, 16); // 明天才滿 30 → 29，不出現
        $f = $this->member('沒填生日算三十', '女', 1996);              // 只有出生年 → 30，要出現

        $this->assertSame([40, 41, 41, 30, 29, 30], array_map(fn (User $u) => $u->profile->fresh()->age(), [$a, $b, $c, $d, $e, $f]));

        $html = $this->names($me);
        foreach (['生日還沒到實際四十', '生日過了實際三十', '沒填生日算三十'] as $yes) {
            $this->assertStringContainsString($yes, $html, "{$yes} 應該出現");
        }
        foreach (['生日過了實際四十一', '沒填生日算四十一', '生日還沒到實際二十九'] as $no) {
            $this->assertStringNotContainsString($no, $html, "{$no} 不該出現");
        }
    }

    public function test_only_min_or_only_max_and_height_weight_still_widened(): void
    {
        $me = $this->member('我', '男', 1980);
        $me->profile->forceFill(['pref_age_min' => 40])->save();
        $this->member('四十歲姊妹', '女', 1986);
        $this->member('三十九歲姊妹', '女', 1987);
        $html = $this->names($me);
        $this->assertStringContainsString('四十歲姊妹', $html);
        $this->assertStringNotContainsString('三十九歲姊妹', $html);

        $me->profile->forceFill(['pref_age_min' => null, 'pref_age_max' => 39])->save();
        $html = $this->names($me);
        $this->assertStringContainsString('三十九歲姊妹', $html);
        $this->assertStringNotContainsString('四十歲姊妹', $html);

        // 身高、體重沒有公開，條件還是放寬到 5 一格（這次沒有動）
        $me->profile->forceFill(['pref_age_max' => null, 'pref_height_min' => 162, 'pref_height_max' => 162])->save();
        $f = Profile::preferenceFilter($me->profile->fresh());
        $this->assertSame([160, 164], [$f['height_min'], $f['height_max']]);
        $this->assertSame([null, null], [$f['age_min'], $f['age_max']]);
    }
}
