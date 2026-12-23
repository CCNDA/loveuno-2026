<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\Profile;
use App\Models\User;
use App\Support\Onboarding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 新會員開通流程（熊叔叔 2026-12-21 TG；小秘信 1a298aa39e6c3d15）：
// 註冊 → Email → 手機 → 填個人資料 → 自我介紹 → 交友條件（熊叔叔 12/23 加）才開通；沒開通每次登入都導到還沒完成的那步；開通時協會帳號傳歡迎紙條。
class OnboardingFlowTest extends TestCase
{
    use RefreshDatabase;

    private function newMember(array $profile = []): User
    {
        $u = User::factory()->notOnboarded()->create(['password' => 'secret-pass-1', 'name' => '新會員' . fake()->numberBetween(1, 9999)]); // 暱稱限 20 字，factory 的英文名偶爾超過（CI 12/21 抓到）
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990] + $profile);

        return $u;
    }

    private function fullProfileForm(User $u, array $over = []): array
    {
        return $over + [
            'name' => $u->name, 'faith' => '基督徒', 'marital' => '未婚', 'children' => '無',
            'education' => '大學', 'blood_type' => 'O', 'smoking' => '不抽', 'drinking' => '不喝',
        ];
    }

    private function validOptions(): array
    {
        // 選項值照 ProfileOptions，避免寫死不合法的值
        $o = \App\Support\ProfileOptions::class;
        $first = fn ($list) => is_array($list) ? (array_is_list($list) ? $list[0] : array_key_first($list)) : null;

        return [
            'faith' => $first($o::FAITH), 'marital' => $first($o::maritalFor('')), 'children' => $first($o::CHILDREN),
            'education' => $first($o::EDUCATION), 'blood_type' => $first($o::BLOOD), 'smoking' => $first($o::SMOKING), 'drinking' => $first($o::DRINKING),
        ];
    }

    public function test_not_onboarded_member_is_sent_to_profile_page_from_member_pages(): void
    {
        $u = $this->newMember();
        foreach (['/me', '/notes', '/diaries/create'] as $path) {
            $this->actingAs($u)->get($path)->assertRedirect(route('profile.edit'));
        }
        // 個人資料頁本身、帳號設定、登出要能進
        $this->actingAs($u)->get(route('profile.edit'))->assertOk()->assertSee('填好個人資料、自我介紹，設定交友條件就開通了')->assertSee('aria-current="step"', false);
        $this->actingAs($u)->get(route('center.account'))->assertOk();
    }

    public function test_login_goes_to_profile_page_until_onboarded(): void
    {
        $u = $this->newMember();
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1']);
        // 登入後的首頁是動態牆：沒開通也要導走，往下拉的請求給 403（小雙 12/21 必修 1）
        $this->get(route('home'))->assertRedirect(route('profile.edit'));
        $this->get(route('home'), ['X-Wall-More' => '1'])->assertForbidden();
        $this->get('/me')->assertRedirect(route('profile.edit'));
    }

    public function test_saving_full_profile_onboards_and_sends_welcome_note(): void
    {
        $sender = User::factory()->create(['name' => '愛諾園小幫手', 'is_admin' => true]);
        config(['loveuno.welcome_sender_id' => $sender->id]);
        $u = $this->newMember();

        // 缺必填不能開通
        $this->actingAs($u)->put(route('profile.update'), ['name' => $u->name] + array_diff_key($this->validOptions(), ['drinking' => 1]))->assertSessionHasErrors('drinking');
        $this->assertNull($u->fresh()->profile_completed_at);

        // 個人資料填完還不算開通（熊叔叔 12/21：自我介紹也要）→ 帶去自我介紹頁；其他會員頁也導去自我介紹
        $this->actingAs($u)->put(route('profile.update'), ['name' => $u->name] + $this->validOptions())
            ->assertRedirect(route('profile.intro'));
        $this->assertNull($u->fresh()->profile_completed_at);
        $this->actingAs($u->fresh())->get('/notes')->assertRedirect(route('profile.intro'));
        $this->actingAs($u->fresh())->get(route('profile.intro'))->assertOk()->assertSee('下一步：寫好自我介紹');
        // 自我介紹太短不能開通
        $this->actingAs($u->fresh())->put(route('profile.intro.update'), $this->introForm(['intro' => '太短']))->assertSessionHasErrors('intro');
        $this->assertNull($u->fresh()->profile_completed_at);
        // 自我介紹寫好還不算開通（熊叔叔 12/23）→ 帶去交友條件
        $this->actingAs($u->fresh())->put(route('profile.intro.update'), $this->introForm())
            ->assertRedirect(route('center.preferences'))->assertSessionHas('status', Onboarding::TO_PREFS_STATUS);
        $this->assertNull($u->fresh()->profile_completed_at);
        $this->assertSame(0, Note::where('recipient_id', $u->id)->count());
        $this->actingAs($u->fresh())->get('/notes')->assertRedirect(route('center.preferences'));
        // 交友條件按存檔 → 開通，帶到自己的會員頁、有歡迎提示
        $this->actingAs($u->fresh())->put(route('center.preferences.update'), ['pref_age_min' => 25, 'pref_age_max' => 40])
            ->assertRedirect(route('members.show', $u))->assertSessionHas('status', Onboarding::WELCOME_NOTE_STATUS);
        $this->assertNotNull($u->fresh()->profile_completed_at);
        $this->assertSame(25, (int) $u->fresh()->profile->pref_age_min);
        $this->actingAs($u->fresh())->get('/me')->assertStatus(302)->assertRedirectContains('/members/');

        $notes = Note::where('recipient_id', $u->id)->get();
        $this->assertCount(1, $notes);
        $this->assertSame($sender->id, $notes[0]->sender_id);
        $this->assertSame('歡迎來到愛諾園', $notes[0]->title);

        // 再存一次不會再開通、不會再傳
        $this->actingAs($u->fresh())->put(route('profile.update'), ['name' => $u->name] + $this->validOptions());
        $this->assertSame(1, Note::where('recipient_id', $u->id)->count());
    }

    public function test_autosave_completing_profile_onboards_and_redirects(): void
    {
        config(['loveuno.welcome_sender_id' => 0]);
        $u = $this->newMember();
        $opts = $this->validOptions();
        $last = array_key_last($opts);
        foreach ($opts as $k => $v) {
            $res = $this->actingAs($u)->patchJson(route('profile.patch'), [$k => $v])->assertOk();
            if ($k !== $last) {
                $res->assertJsonMissingPath('redirect');
                $this->assertNull($u->fresh()->profile_completed_at, "填到 $k 還不能開通");
            }
        }
        // 個人資料最後一欄 → 轉自我介紹（還沒開通）
        $res->assertJsonPath('redirect', route('profile.intro'));
        $this->assertNull($u->fresh()->profile_completed_at);
        $intro = $this->introForm();
        $ik = array_key_last($intro);
        foreach ($intro as $k => $v) {
            $res = $this->actingAs($u->fresh())->patchJson(route('profile.intro.patch'), [$k => $v])->assertOk();
            if ($k !== $ik) {
                $res->assertJsonMissingPath('redirect');
            }
        }
        // 自我介紹最後一欄 → 轉交友條件（還沒開通）
        $res->assertJsonPath('redirect', route('center.preferences'));
        $this->assertNull($u->fresh()->profile_completed_at);
        // 交友條件自動存檔：只存、不開通、不彈走（不然改第一欄就設不完；熊叔叔 12/23「到交友條件都設定完」）
        foreach (['pref_age_min' => 25, 'pref_age_max' => 40, 'pref_faith' => \App\Support\ProfileOptions::FAITH[0]] as $k => $v) {
            $this->actingAs($u->fresh())->patchJson(route('center.preferences.patch'), [$k => $v])->assertOk()->assertJsonMissingPath('redirect');
            $this->assertNull($u->fresh()->profile_completed_at, "交友條件自動存 $k 不能開通");
        }
        $this->actingAs($u->fresh())->get('/notes')->assertRedirect(route('center.preferences'));
        // 按「完成，開通帳號」才開通（自動存過的條件留著）
        $this->actingAs($u->fresh())->put(route('center.preferences.update'), ['pref_age_min' => 25, 'pref_age_max' => 40, 'pref_faith' => \App\Support\ProfileOptions::FAITH[0]])
            ->assertRedirect(route('members.show', $u))->assertSessionHas('status', Onboarding::WELCOME_STATUS);
        $this->assertNotNull($u->fresh()->profile_completed_at);
        $this->actingAs($u->fresh())->get('/notes')->assertOk();
    }

    public function test_intro_first_then_profile_opens_on_profile_save(): void
    {
        $u = $this->newMember();
        $this->actingAs($u)->put(route('profile.intro.update'), $this->introForm())->assertRedirect(route('profile.edit'));
        $this->assertNull($u->fresh()->profile_completed_at);
        // 交友條件比前兩步早送：不開通，帶回還沒好的那步
        $this->actingAs($u->fresh())->put(route('center.preferences.update'), [])->assertRedirect(route('profile.edit'));
        $this->assertNull($u->fresh()->profile_completed_at);
        $this->actingAs($u->fresh())->put(route('profile.update'), ['name' => $u->name] + $this->validOptions())->assertRedirect(route('center.preferences'));
        $this->assertNull($u->fresh()->profile_completed_at);
        $this->actingAs($u->fresh())->put(route('center.preferences.update'), [])->assertRedirect(route('members.show', $u));
        $this->assertNotNull($u->fresh()->profile_completed_at);
    }

    public function test_no_welcome_note_when_sender_not_configured(): void
    {
        config(['loveuno.welcome_sender_id' => 0]);
        $u = $this->newMember();
        $this->actingAs($u)->put(route('profile.update'), ['name' => $u->name] + $this->validOptions())->assertRedirect(route('profile.intro'));
        $this->actingAs($u->fresh())->put(route('profile.intro.update'), $this->introForm())->assertRedirect(route('center.preferences'));
        $this->actingAs($u->fresh())->put(route('center.preferences.update'), [])->assertRedirect(route('members.show', $u));
        $this->assertNotNull($u->fresh()->profile_completed_at);
        $this->assertSame(0, Note::where('recipient_id', $u->id)->count());
    }

    public function test_phone_verified_new_member_goes_to_profile_page(): void
    {
        $u = User::factory()->notOnboarded()->phoneUnverified()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $this->assertFalse(Onboarding::done($u));
        $this->actingAs($u)->get(route('phone.notice'))->assertOk()->assertSee('開通帳號的三個步驟', false);

        // 手機認證成功 → 個人資料頁（不是首頁）
        $code = null;
        \Illuminate\Support\Facades\Log::listen(function ($e) use (&$code) {
            if (preg_match('/認證碼 (\d{6})/u', (string) ($e->context['text'] ?? ''), $m)) {
                $code = $m[1];
            }
        });
        $this->actingAs($u)->post('/phone/send', ['phone' => '0912345671'])->assertRedirect('/phone/verify');
        $this->assertNotNull($code);
        $this->actingAs($u)->post('/phone/verify', ['code' => $code])->assertRedirect(route('profile.edit'));
    }

    public function test_existing_and_admin_accounts_are_not_blocked(): void
    {
        $old = User::factory()->create(['name' => '舊會員甲']); // 預設已開通（等同 migration 補值）；暱稱限 20 字，固定名字（小雙 12/23：Faker 長名字 CI 偶發紅）
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1985]);
        $this->actingAs($old)->get('/notes')->assertOk();

        $admin = User::factory()->notOnboarded()->create(['is_admin' => true]);
        $this->assertTrue(Onboarding::done($admin));
    }

    public function test_register_sent_page_shows_three_steps(): void
    {
        config(['loveuno.registration_open' => true]); // phpunit.xml 預設註冊關閉（小雙 12/21）
        $html = $this->withSession(['register_email' => 'x@example.invalid'])->get(route('register.sent'));
        if ($html->status() === 404) {
            $this->markTestSkipped('註冊沒開');
        }
        $html->assertOk()->assertSee('開通帳號的三個步驟', false);
    }

    // 熊叔叔 12/21 按甲：舊帳號不擋，登入後上方提醒缺什麼、可以關掉、填齊就不再出現
    public function test_existing_member_sees_dismissible_nudge_until_filled(): void
    {
        $old = User::factory()->create(['name' => '舊會員乙']);
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1980] + $this->validOptions()); // 個人資料齊、自我介紹沒寫（像舊站匯入）
        $html = $this->actingAs($old)->get('/notes')->assertOk()->getContent();
        $this->assertStringContainsString('class="profile-nudge"', $html);
        $this->assertStringContainsString('您的檔案還缺：個人標題、慣用語言、興趣、自我介紹（30 字以上）、交友條件', $html);
        $this->assertStringContainsString('href="' . route('profile.intro') . '"', $html);
        // 自我介紹頁本身不顯示
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($old)->get(route('profile.intro'))->getContent());
        // 關掉：這次登入不再出現
        $this->actingAs($old)->from('/notes')->post(route('profile.nudge.dismiss'))->assertRedirect('/notes');
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($old)->get('/notes')->getContent());
        // 下次登入（新 session）又出現
        $this->flushSession();
        $this->assertStringContainsString('class="profile-nudge"', $this->actingAs($old)->get('/notes')->getContent());
        // 自我介紹填齊、交友條件沒存過：只剩交友條件，「去填」到交友條件頁（熊叔叔 12/23 開通多一步，提醒也多一步）
        $old->profile->update($this->introForm());
        $html = $this->actingAs($old->fresh())->get('/notes')->getContent();
        $this->assertStringContainsString('您的檔案還缺：交友條件。', $html);
        $this->assertStringContainsString('href="' . route('center.preferences') . '"', $html);
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($old->fresh())->get(route('center.preferences'))->getContent());
        // 已開通的舊會員在交友條件按存檔：照舊回交友條件頁，不被帶走
        $this->actingAs($old->fresh())->put(route('center.preferences.update'), [])->assertRedirect(route('center.preferences'));
        // 填齊就不再出現
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($old->fresh())->get('/notes')->getContent());
    }

    public function test_nudge_points_to_profile_page_when_profile_fields_missing_and_skips_admin(): void
    {
        $old = User::factory()->create(['name' => '舊會員丙']);
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1980]);
        $html = $this->actingAs($old)->get('/notes')->getContent();
        $this->assertStringContainsString('您的檔案還缺：信仰、婚姻狀況', $html);
        $this->assertStringContainsString('href="' . route('profile.edit') . '"', $html);

        $admin = User::factory()->create(['is_admin' => true]);
        Profile::create(['user_id' => $admin->id, 'gender' => '男', 'birth_year' => 1980]);
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($admin)->get('/notes')->getContent());
    }

    // 小雙 12/21 必修 2：新會員點得開歡迎紙條、不用互送禮物就能回；協會帳號沒手機、沒檔案、暫停也一樣
    public function test_new_member_can_open_and_reply_to_welcome_note(): void
    {
        $sender = User::factory()->create(['name' => '愛諾園小幫手', 'is_active' => false]); // 協會帳號：暫停（不進名單）、沒有個人檔案；要登入回信所以手機認證過
        config(['loveuno.welcome_sender_id' => $sender->id]);
        $u = $this->newMember($this->validOptions() + $this->introFilledValues());
        $this->actingAs($u)->put(route('profile.update'), $this->fullProfileForm($u, $this->validOptions()))
            ->assertRedirect(route('center.preferences'));
        $this->actingAs($u)->put(route('center.preferences.update'), [])
            ->assertRedirect(route('members.show', $u))->assertSessionHas('status', Onboarding::WELCOME_NOTE_STATUS);
        $note = Note::where('recipient_id', $u->id)->firstOrFail();

        $page = $this->actingAs($u)->get(route('notes.thread', $note))->assertOk();
        $page->assertDontSee('要先互送禮物')->assertDontSee('要檢舉的話');
        $this->actingAs($u)->post(route('notes.store', $sender), ['thread' => $note->id, 'body' => '謝謝！'])->assertRedirect();
        $this->assertSame(2, Note::where('thread_id', $note->id)->count());

        // 協會帳號（暫停中、不在名單）登入也能回會員（小布 12/21 複審）
        $this->flushSession(); // 換人登入（session 裡留著會員的密碼指紋會被登出）
        $this->actingAs($sender)->get(route('notes.thread', $note))->assertOk()->assertDontSee('要先互送禮物');
        $this->actingAs($sender)->post(route('notes.store', $u), ['thread' => $note->id, 'body' => '不客氣，有問題再問我們。'])->assertRedirect();
        $this->assertSame(3, Note::where('thread_id', $note->id)->count());
    }

    public function test_welcome_status_does_not_mention_note_when_no_sender(): void
    {
        config(['loveuno.welcome_sender_id' => 0]);
        $u = $this->newMember($this->validOptions() + $this->introFilledValues());
        $this->actingAs($u)->put(route('profile.update'), $this->fullProfileForm($u, $this->validOptions()));
        $this->actingAs($u)->put(route('center.preferences.update'), [])
            ->assertSessionHas('status', Onboarding::WELCOME_STATUS);
    }

    // 小雙／小布 12/21 必修 3：沒開通時看得到自己的照片（站內 photos.show），看不到別人的；戀愛履歷不顯示
    public function test_not_onboarded_can_load_own_photo_route_only_and_love_section_hidden(): void
    {
        $u = $this->newMember();
        $other = User::factory()->create();
        Profile::create(['user_id' => $other->id, 'gender' => '男', 'birth_year' => 1985]);
        $own = $this->actingAs($u)->get(route('photos.show', $u));
        $this->assertNotSame(302, $own->status()); // 沒照片是 404，重點是不被導去個人資料頁
        $this->actingAs($u)->get(route('photos.show', $other))->assertRedirect(route('profile.edit'));
        $this->actingAs($u)->get(route('profile.edit'))->assertOk()->assertDontSee('action="' . route('profile.love.update') . '"', false);
    }

    // 小布 12/21 a：個人資料已經齊、自我介紹還沒寫，回個人資料頁改一欄不要被彈到自我介紹頁
    public function test_patch_on_already_filled_profile_does_not_bounce(): void
    {
        $u = $this->newMember($this->validOptions());
        $this->actingAs($u)->patchJson(route('profile.patch'), ['drinking' => $this->validOptions()['drinking']])
            ->assertOk()->assertJsonMissingPath('redirect');
    }

    private function introFilledValues(): array
    {
        return $this->introForm();
    }

    // 熊叔叔 12/21 TG 甲：沒開通的不出現在別人的名單（認識朋友、歡迎新朋友），打網址也打不開；開通後就出現
    public function test_unopened_member_is_hidden_from_others_until_opened(): void
    {
        $viewer = User::factory()->create(['name' => '看的人']);
        Profile::create(['user_id' => $viewer->id, 'gender' => '男', 'birth_year' => 1988] + $this->validOptions())
            ->forceFill(['preferences_saved_at' => now()])->save(); // 認識朋友要先存過條件才列人
        $hidden = User::factory()->notOnboarded()->create(['name' => '還沒開通的人']);
        Profile::create(['user_id' => $hidden->id, 'gender' => '女', 'birth_year' => 1990] + $this->validOptions());

        $this->actingAs($viewer)->get(route('members.index'))->assertOk()->assertDontSee('還沒開通的人');
        $this->actingAs($viewer)->get(route('home'))->assertOk()->assertDontSee('還沒開通的人');
        $this->actingAs($viewer)->get(route('members.show', $hidden))->assertNotFound();
        $this->assertFalse($hidden->profileOpenTo($viewer));

        $hidden->forceFill(['profile_completed_at' => now()])->save();
        $this->actingAs($viewer)->get(route('members.index'))->assertOk()->assertSee('還沒開通的人');
        $this->actingAs($viewer)->get(route('members.show', $hidden))->assertOk();
    }

    // 小雙 12/21 複審：手機認證過期的舊帳號停在認證頁時，提醒條不出現（去填、關掉都會被擋回來）
    public function test_nudge_hidden_while_phone_verification_expired(): void
    {
        $old = User::factory()->phoneUnverified()->create();
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1980]);
        $this->actingAs($old)->get(route('phone.notice'))->assertOk()->assertDontSee('class="profile-nudge"', false);
        // 沒開通的人在個人資料頁看不到「回我的檔案」（點了會被擋回來）
        $this->flushSession();
        $new = $this->newMember();
        $this->actingAs($new)->get(route('profile.edit'))->assertOk()->assertDontSee('回我的檔案');
        $this->actingAs($new)->get(route('profile.intro'))->assertOk()->assertDontSee('回我的檔案');
    }

    // 小雙 12/21 複審備忘：協會帳號只收發紙條，猜 ID 直打送禮／約會也不行
    public function test_cannot_gift_or_date_welcome_sender(): void
    {
        $sender = User::factory()->create(['name' => '愛諾園小幫手', 'is_active' => false]);
        Profile::create(['user_id' => $sender->id, 'gender' => '女', 'birth_year' => 1990]);
        config(['loveuno.welcome_sender_id' => $sender->id]);
        $m = User::factory()->create();
        Profile::create(['user_id' => $m->id, 'gender' => '男', 'birth_year' => 1985] + $this->validOptions());
        $this->actingAs($m)->get(route('gifts.create', $sender))->assertNotFound();
        $this->actingAs($m)->post(route('gifts.store', $sender), [])->assertNotFound();
        $this->actingAs($m)->get(route('meetups.create', $sender))->assertNotFound();
        // 對照：一般會員之間照常（送禮頁打得開）
        $other = User::factory()->create();
        Profile::create(['user_id' => $other->id, 'gender' => '女', 'birth_year' => 1990] + $this->validOptions());
        $this->actingAs($m)->get(route('gifts.create', $other))->assertOk();
    }

    // 熊叔叔 12/23 21:1x TG「沒有設定完就是登入後就又回到設定的位置」：每次登入都導回還沒完成的那一步，登出再登入也一樣
    public function test_login_returns_to_unfinished_step_each_time(): void
    {
        config(['loveuno.welcome_sender_id' => 0]);
        $u = $this->newMember();
        $login = function () use ($u) {
            $this->flushSession();
            $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1']);

            return $this->get(route('home'));
        };
        $logout = fn () => $this->post(route('logout'));

        // 第 1 步沒好 → 個人資料
        $login()->assertRedirect(route('profile.edit'))->assertSessionHas('status', Onboarding::TO_PROFILE_STATUS);
        $this->put(route('profile.update'), ['name' => $u->name] + $this->validOptions())->assertRedirect(route('profile.intro'));
        $logout();
        // 第 2 步沒好 → 自我介紹（登出再登入也一樣）
        $login()->assertRedirect(route('profile.intro'))->assertSessionHas('status', Onboarding::TO_INTRO_STATUS);
        $logout();
        $login()->assertRedirect(route('profile.intro'));
        $this->put(route('profile.intro.update'), $this->introForm())->assertRedirect(route('center.preferences'));
        // 交友條件只自動存了一欄、沒按完成就登出 → 再登入回到交友條件
        $this->patchJson(route('center.preferences.patch'), ['pref_age_min' => 30])->assertOk()->assertJsonMissingPath('redirect');
        $logout();
        $login()->assertRedirect(route('center.preferences'))->assertSessionHas('status', Onboarding::PREFS_PENDING_STATUS);
        $this->get('/me')->assertRedirect(route('center.preferences'));
        $this->get(route('center.preferences'))->assertOk()
            ->assertSee('最後一步：設定交友條件就開通了')->assertSee('完成，開通帳號')->assertSee('aria-current="step"', false)
            ->assertDontSee('class="center-tabs"', false)
            ->assertSee('data-autosave-keep-submit', false); // 自動存檔表單平常藏存檔鈕，開通流程要留著（截圖抓到）
        $this->put(route('center.preferences.update'), ['pref_age_min' => 30])->assertRedirect(route('members.show', $u));
        $this->assertNotNull($u->fresh()->profile_completed_at);
        $logout();
        // 走完了：登入就是首頁
        $login()->assertOk();
    }

    // 三步都完成的舊會員：登入、改自我介紹、改個人資料都照舊，不會被帶去交友條件
    public function test_opened_member_is_not_pulled_into_onboarding(): void
    {
        $old = User::factory()->create(['name' => '舊會員丁', 'password' => 'secret-pass-1']); // 會打 profile.update：暱稱固定在 20 字內（小雙 12/23 CI 紅燈）
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1980] + $this->validOptions() + $this->introForm());
        $this->post(route('login.store'), ['email' => $old->email, 'password' => 'secret-pass-1']);
        $this->get(route('home'))->assertOk(); // 交友條件沒存過也不擋（只有提醒條）
        $this->put(route('profile.intro.update'), $this->introForm(['headline' => '改一下標題']))
            ->assertRedirect(route('members.show', ['user' => $old, 'tab' => 'intro']));
        $this->put(route('profile.update'), $this->fullProfileForm($old, $this->validOptions()))->assertRedirect(route('members.show', $old));
        $this->patchJson(route('profile.intro.patch'), ['headline' => '再改一次'])->assertOk()->assertJsonMissingPath('redirect');
        $this->get(route('center.preferences'))->assertOk()->assertSee('class="center-tabs"', false)->assertDontSee('完成，開通帳號')->assertDontSee('data-autosave-keep-submit', false);
    }

    // 小布 12/23 審查 1：舊站匯入的已開通會員，交友條件有填但沒有存檔時間（匯入不補 preferences_saved_at）→ 不提醒交友條件，跟認識朋友的判斷一樣
    public function test_imported_member_with_legacy_preferences_gets_no_preferences_nudge(): void
    {
        $old = User::factory()->create(['name' => '舊會員戊']);
        Profile::create(['user_id' => $old->id, 'gender' => '男', 'birth_year' => 1980, 'pref_place' => '台北市'] + $this->validOptions() + $this->introForm());
        $this->assertNull($old->profile->preferences_saved_at);
        $this->assertStringNotContainsString('class="profile-nudge"', $this->actingAs($old)->get('/notes')->assertOk()->getContent());
        // 認識朋友也認定設過了（同一個判斷）
        $this->actingAs($old)->get(route('members.index'))->assertOk()->assertDontSee('設定交友條件');
        $this->assertTrue($old->profile->hasSetPreferences());
        // 對照：條件也沒填的才提醒
        $old->profile->update(['pref_place' => '']);
        $this->assertStringContainsString('您的檔案還缺：交友條件。', $this->actingAs($old->fresh())->get('/notes')->getContent());
    }

    // 小布 12/23 審查 3：開通中按「完成，開通帳號」驗證失敗 → 回交友條件頁、帶錯誤、不開通
    public function test_onboarding_preferences_validation_error_stays_and_does_not_open(): void
    {
        $u = $this->newMember($this->validOptions() + $this->introForm());
        $this->actingAs($u)->from(route('center.preferences'))
            ->put(route('center.preferences.update'), ['pref_age_min' => 40, 'pref_age_max' => 30])
            ->assertRedirect(route('center.preferences'))->assertSessionHasErrors('pref_age_max');
        $this->assertNull($u->fresh()->profile_completed_at);
        $this->assertNull($u->fresh()->profile->preferences_saved_at);
        $this->actingAs($u->fresh())->get(route('center.preferences'))->assertOk()->assertSee('完成，開通帳號');
    }

    // 熊叔叔 12/23 21:4x「如果我想回頭看前面的步驟能怎麼做？」：已完成的小步可以點回去，改完存檔再帶回下一步、不開通
    public function test_can_go_back_to_finished_steps_without_opening(): void
    {
        $u = $this->newMember($this->validOptions() + $this->introForm());
        $html = $this->actingAs($u)->get(route('center.preferences'))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('profile.edit') . '">個人資料</a>', $html);
        $this->assertStringContainsString('<a href="' . route('profile.intro') . '">自我介紹</a>', $html);
        $this->assertStringContainsString('<strong aria-current="step">交友條件</strong>', $html);
        $this->assertStringNotContainsString('data-onboard-next', $html); // 已經在最後一步
        // 點回個人資料：不被導走；目前那步不給連結、還沒完成的也不給
        $html = $this->actingAs($u)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('<strong aria-current="step">個人資料</strong>', $html);
        $this->assertStringContainsString('<a href="' . route('profile.intro') . '">自我介紹</a>', $html); // 已完成的照進度可點（小雙 12/23）
        $this->assertStringNotContainsString('<a href="' . route('center.preferences') . '">交友條件</a>', $html);
        $this->assertStringContainsString('繼續下一步：交友條件', $html); // 自動存檔頁沒有存檔鈕，給一條回去的路
        // 自動存檔改一欄：不彈走、不開通
        $this->actingAs($u)->patchJson(route('profile.patch'), ['drinking' => $this->validOptions()['drinking']])->assertOk()->assertJsonMissingPath('redirect');
        // 整頁存檔：帶回交友條件、不開通
        $this->actingAs($u)->put(route('profile.update'), $this->fullProfileForm($u, $this->validOptions()))->assertRedirect(route('center.preferences'));
        $this->assertNull($u->fresh()->profile_completed_at);
        // 點回自我介紹：不被導走，存檔帶回交友條件、不開通
        $html = $this->actingAs($u->fresh())->get(route('profile.intro'))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('profile.edit') . '">個人資料</a>', $html);
        $this->actingAs($u->fresh())->put(route('profile.intro.update'), $this->introForm(['headline' => '改一下']))->assertRedirect(route('center.preferences'));
        $this->assertNull($u->fresh()->profile_completed_at);

        // 還在第 1 步的人：後面的小步都沒有連結、也沒有「繼續下一步」
        $this->flushSession();
        $new = $this->newMember();
        $html = $this->actingAs($new)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-onboard-next', $html);
        $this->assertStringNotContainsString('<a href="' . route('profile.intro') . '">', $html);
    }

    // 小雙 12/23：步驟條照實際進度打勾，不照現在在第幾頁
    public function test_step_bar_follows_actual_progress(): void
    {
        // 第 1 步還沒填完、手打交友條件網址：前兩步不能標成完成、也不給連結
        $new = $this->newMember();
        $html = $this->actingAs($new)->get(route('center.preferences'))->assertOk()->getContent();
        $this->assertStringContainsString('<strong aria-current="step">交友條件</strong>', $html);
        $this->assertStringNotContainsString('<a href="' . route('profile.edit') . '">個人資料</a>', $html);
        $this->assertStringNotContainsString('<span aria-hidden="true">✓</span>', $html); // 小步都沒打勾
        $this->assertStringNotContainsString('data-onboard-next', $html);
        // 走到第 3 步的人點回第 1 步：自我介紹已完成，要打勾、可以點
        $this->flushSession();
        $u = $this->newMember($this->validOptions() + $this->introForm());
        $html = $this->actingAs($u)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('profile.intro') . '">自我介紹</a>', $html);
        $this->assertStringNotContainsString('<a href="' . route('center.preferences') . '">交友條件</a>', $html); // 還沒完成的不給連結
    }
}
