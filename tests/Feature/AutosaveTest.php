<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 即時存檔（熊叔叔 2026-11-05「沒有存檔是要做成即時存檔，這個要走 rest api 即時儲存」）
class AutosaveTest extends TestCase
{
    use RefreshDatabase;

    private function me(): User
    {
        $u = User::factory()->create(['name' => '原本']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'faith' => '基督徒', 'job' => '老師']);

        return $u;
    }

    public function test_patch_saves_only_the_sent_field(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['height' => '165'])->assertOk()->assertJsonPath('saved', ['height']);
        $p = $u->profile->fresh();
        $this->assertSame(165, (int) $p->height);
        $this->assertSame('老師', $p->job);      // 沒送的欄位不動
        $this->assertSame('基督徒', $p->faith);   // 必填但沒送：不擋這次存檔
        $this->actingAs($u)->patchJson(route('profile.patch'), ['name' => '  新暱稱 '])->assertOk();
        $this->assertSame('新暱稱', $u->fresh()->name);
    }

    public function test_invalid_or_empty_required_is_422_and_not_saved(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['faith' => ''])->assertStatus(422)->assertJsonValidationErrors('faith');
        $this->assertSame('基督徒', $u->profile->fresh()->faith);
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => '2', 'birth_day' => '30'])->assertStatus(422)->assertJsonValidationErrors('birth_day');
        $this->actingAs($u)->patchJson(route('profile.patch'), ['gender' => '男', 'is_admin' => 1])->assertStatus(422); // 不認得的欄位不存
        $this->assertSame('女', $u->profile->fresh()->gender);
        $this->assertFalse((bool) $u->fresh()->is_admin);
    }

    public function test_intro_arrays_and_checkbox(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['hobbies' => ['電視電影', '音樂欣賞']])->assertOk();
        $this->assertSame(['音樂欣賞', '電視電影'], $u->profile->fresh()->hobbies); // 照選項順序
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['hobbies' => []])->assertStatus(422)->assertJsonValidationErrors('hobbies');
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['hobbies' => ['音樂欣賞', '戶外活動', '電視電影', '泡茶聊天']])->assertStatus(422);
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['church_visible' => true])->assertOk();
        $this->assertTrue((bool) $u->profile->fresh()->church_visible);
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['intro' => '太短'])->assertStatus(422);
    }

    // 改錯跳紅字、再改回已存好的值：內容跟上次存好的一樣不會再送，但紅字要清掉（小雙 12/23 PR #34 附記）。
    // 專案沒有 JS 測試環境，這裡鎖住「略過送出」那一行要清錯誤；行為用 node 假 DOM 實跑過（見 PR 說明）
    public function test_autosave_clears_stale_error_when_value_returns_to_saved(): void
    {
        $js = file_get_contents(public_path('js/autosave.js'));
        // 取出「內容跟上次一樣」那個 if 區塊，鎖住裡面兩件事：清紅字、表單沒紅字了才收「沒有存到」提示（小布 12/23 審）
        $this->assertSame(1, preg_match('/if \(lastSaved\[key\] === sent\) \{(.*?)\n\s*return;\s*\}/s', $js, $m), '找不到略過送出的區塊');
        $this->assertStringContainsString("names.forEach(function (n) { setError(n, ''); });", $m[1]);
        $this->assertStringContainsString("!form.querySelector('[aria-invalid=\"true\"]')) { toast.hidden = true; }", $m[1]);
    }

    public function test_pages_have_autosave_hooks_and_guest_cannot_patch(): void
    {
        $u = $this->me();
        $this->actingAs($u)->get(route('profile.edit'))->assertSee('data-autosave="' . route('profile.patch') . '"', false)->assertSee('id="toast"', false);
        $this->actingAs($u)->get(route('profile.intro'))->assertSee('data-autosave="' . route('profile.intro.patch') . '"', false);
        auth()->logout();
        $this->patchJson(route('profile.patch'), ['height' => '170'])->assertUnauthorized();
    }

    public function test_settings_and_preferences_patch(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('settings.patch'), ['notify_email' => false, 'is_active' => true, 'font_size' => 'large', 'font_family' => 'system', 'script' => 'hant'])
            ->assertOk()->assertJsonPath('reload', true)->assertJsonPath('note', null);
        $this->assertSame('large', $u->fresh()->font_size);
        $this->actingAs($u)->patchJson(route('settings.patch'), ['notify_email' => false, 'is_active' => false, 'font_size' => 'large', 'font_family' => 'system', 'script' => 'hant'])
            ->assertOk()->assertJsonPath('reload', false);
        $this->assertFalse((bool) $u->fresh()->is_active);
        $this->actingAs($u)->patchJson(route('settings.patch'), ['font_size' => 'huge', 'script' => 'hant'])->assertStatus(422);
        $this->actingAs($u)->get(route('center.account'))->assertDontSee('設定存好了'); // 即時存檔不留整頁提示

        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_age_min' => '30', 'pref_age_max' => '40'])->assertOk();
        $this->assertSame(30, (int) $u->profile->fresh()->pref_age_min);
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_age_min' => '45', 'pref_age_max' => '40'])->assertStatus(422)->assertJsonValidationErrors('pref_age_max');
        $this->assertSame(30, (int) $u->profile->fresh()->pref_age_min);
    }

    public function test_cover_preset_patch(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('cover.preset.patch'), ['cover_preset' => '4'])->assertOk();
        $this->assertSame(4, (int) $u->profile->fresh()->cover_preset);
        $this->actingAs($u)->patchJson(route('cover.preset.patch'), ['cover_preset' => '12'])->assertStatus(422);
        $this->assertSame(4, (int) $u->profile->fresh()->cover_preset);
    }

    // 小布 11/5 審查：伺服器不能信任前端的分組（只送一組裡的一欄）
    public function test_partial_group_patches_are_checked_against_saved_values(): void
    {
        $u = $this->me();
        \Illuminate\Support\Facades\DB::table('bible_verses')->insert([
            ['book' => 43, 'chapter' => 3, 'verse' => 16, 'text' => '神愛世人'],
            ['book' => 43, 'chapter' => 3, 'verse' => 17, 'text' => '因為神差他的兒子降世'],
        ]);
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['verse_book' => '約翰福音', 'verse_chapter' => 3, 'verse_verse' => 16])->assertOk();
        // 1. 只送「節」：要跟資料庫裡的書卷、章一起驗，經文跟著換
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['verse_verse' => 99])->assertStatus(422);
        $this->assertSame(16, (int) $u->profile->fresh()->verse_verse);
        $this->actingAs($u)->patchJson(route('profile.intro.patch'), ['verse_verse' => 17])->assertOk();
        $this->assertSame('因為神差他的兒子降世', $u->profile->fresh()->verse_text);
        // 2. 只送「日」：要跟資料庫裡的月份一起檢查
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => 10])->assertOk();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_day' => 31])->assertStatus(422)->assertJsonValidationErrors('birth_day');
        $this->assertSame(10, (int) $u->profile->fresh()->birth_day);
        // 3. 交友條件只送一欄：其他條件不能被清掉
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_age_min' => 30, 'pref_age_max' => 40, 'pref_faith' => '基督徒'])->assertOk();
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_age_max' => 45])->assertOk();
        $p = $u->profile->fresh();
        $this->assertSame([30, 45, '基督徒'], [(int) $p->pref_age_min, (int) $p->pref_age_max, $p->pref_faith]);
        $this->actingAs($u)->patchJson(route('center.preferences.patch'), ['pref_age_max' => 20])->assertStatus(422); // 跟資料庫的下限 30 比
    }

    // 小鹿 11/6 審查：設定只送一欄時，其他設定不能被重設
    public function test_partial_settings_patch_keeps_other_settings(): void
    {
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('settings.patch'), ['notify_email' => true, 'is_active' => true, 'font_size' => 'large', 'font_family' => 'huninn', 'script' => 'hans'])->assertOk();
        $this->actingAs($u)->patchJson(route('settings.patch'), ['font_size' => 'small'])->assertOk();
        $u->refresh();
        $this->assertSame(['small', 'huninn', 'hans', true, true], [$u->font_size, $u->font_family, $u->script, (bool) $u->notify_email, (bool) $u->is_active]);
        $this->actingAs($u)->patchJson(route('settings.patch'), ['is_active' => false])->assertOk();
        $u->refresh();
        $this->assertSame(['small', 'huninn', false, true], [$u->font_size, $u->font_family, (bool) $u->is_active, (bool) $u->notify_email]);
        $this->actingAs($u)->patchJson(route('settings.patch'), ['nothing' => 1])->assertStatus(422);
    }

    // 生日的月和日要一起選才存：只選了月、還沒選日時，即時存檔先送出「月有、日空」，
    // 伺服器回 422，畫面閃一下「沒有存到」（12/28 錄操作影片時抓到）。照經文書卷章節的做法加 data-autosave-together，
    // autosave.js 看到這一組填一半就先不送。專案沒有 JS 測試環境，這裡鎖住頁面上的屬性與 JS 的判斷；行為用 Playwright 實跑（見 PR 說明）
    public function test_birthday_month_and_day_autosave_together(): void
    {
        $u = $this->me();
        $html = $this->actingAs($u)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<form[^>]*data-autosave="' . preg_quote(route('profile.patch'), '/') . '"[^>]*>/s', $html, $m), '找不到個人資料的即時存檔表單');
        $this->assertStringContainsString('data-autosave-groups="birth_month birth_day"', $m[0]);
        $this->assertStringContainsString('data-autosave-together="birth_month birth_day"', $m[0]);
        // JS 端：together 這一組有填有空就不送（全填、全空才送）
        $js = file_get_contents(public_path('js/autosave.js'));
        $this->assertStringContainsString("if (filled > 0 && filled < names.length) { return; }", $js);
        // 伺服器端維持原本的把關：真的只送了月（例如沒有 JS 的舊瀏覽器）照樣 422、不存
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => ''])->assertStatus(422);
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => 10])->assertOk();
        $this->assertSame([2, 10], [(int) $u->profile->fresh()->birth_month, (int) $u->profile->fresh()->birth_day]);
    }
    public function test_birthday_together_hint_is_shown_and_announced(): void
    {
        // 大沈 12/28 建議：畫面直接說「要選完整月日才會存、清除要兩欄都清空」，並用 aria-describedby 讓讀屏唸到
        $u = $this->me();
        $html = $this->actingAs($u)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('id="birthday-together-hint"', $html);
        $this->assertStringContainsString('請選完整月日才會儲存，清除生日請兩欄都清空', $html);
        foreach (['birth_month', 'birth_day'] as $f) {
            $this->assertSame(1, preg_match('/<select id="' . $f . '"[^>]*aria-describedby="([^"]*)"/', $html, $m), "找不到 {$f}");
            $this->assertStringContainsString('birthday-together-hint', $m[1], "{$f} 沒有連到提醒");
        }
    }

    public function test_birthday_clear_only_day_keeps_old_birthday(): void
    {
        // 已有生日，只清「日」就離開：JS 不送（together）；就算舊瀏覽器真的送了半組，伺服器也 422、原本的生日不變
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => 10])->assertOk();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => ''])->assertStatus(422);
        $p = $u->profile->fresh();
        $this->assertSame([2, 10], [(int) $p->birth_month, (int) $p->birth_day]);
    }

    public function test_birthday_clear_both_saves_empty(): void
    {
        // 月日兩欄都清空＝刪除生日：要存成空，回讀兩欄都是 null
        $u = $this->me();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => 2, 'birth_day' => 10])->assertOk();
        $this->actingAs($u)->patchJson(route('profile.patch'), ['birth_month' => '', 'birth_day' => ''])->assertOk();
        $p = $u->profile->fresh();
        $this->assertNull($p->birth_month);
        $this->assertNull($p->birth_day);
    }
}
