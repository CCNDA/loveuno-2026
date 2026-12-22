<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 公測增量同步（舊→新）：legacy:import-export --update-from-legacy（Asana 1220564106252789）
class LegacyIncrementalImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true]);
        BetaChangeRecorder::$importing = false;
        $this->dir = sys_get_temp_dir() . '/lu-inc-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/export.json");
        @rmdir($this->dir);
        BetaChangeRecorder::$importing = false;
        parent::tearDown();
    }

    private function member(int $lid): User
    {
        $u = User::factory()->create(['legacy_id' => $lid, 'name' => '舊名', 'email' => "m{$lid}@example.com"]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚', 'job' => '原職業', 'live_place' => '台北']);

        return $u;
    }

    private function export(int $lid, array $over = []): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => [array_merge([
            'legacy_id' => $lid, 'status' => 2, 'email' => "m{$lid}@example.com", 'password_hash' => password_hash('x', PASSWORD_BCRYPT),
            'nickname' => '舊站新名', 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台中', 'church' => '', 'church_visible' => false,
            'job' => '舊站新職業', 'intro' => '舊站自介', 'photo' => null,
        ], $over)]], JSON_UNESCAPED_UNICODE));
    }

    private function run_(): void
    {
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
    }

    public function test_untouched_fields_follow_legacy_and_nothing_goes_back_to_outbox(): void
    {
        $u = $this->member(1000701);
        DB::table('legacy_outbox')->delete();
        $this->export(1000701);
        $this->run_();
        $u->refresh();
        $this->assertSame('舊站新名', $u->name);
        $this->assertSame('舊站新職業', $u->profile->job);
        $this->assertSame('台中', $u->profile->live_place);
        $this->assertSame(0, DB::table('legacy_outbox')->count(), '從舊站來的不排回寫（防迴圈）');
        $this->assertGreaterThan(0, DB::table('beta_audits')->where('actor', 'sync')->count(), '照樣記 audit，標 sync');
        $this->assertFalse(BetaChangeRecorder::$importing, '指令結束後恢復');
    }

    public function test_fields_member_changed_in_new_site_win(): void
    {
        $u = $this->member(1000702);
        $this->actingAs($u);
        $u->forceFill(['name' => '新版自己改的'])->save();
        $u->profile->update(['job' => '新版職業']);
        auth()->logout();
        $this->export(1000702);
        $this->run_();
        $u->refresh();
        $this->assertSame('新版自己改的', $u->name);
        $this->assertSame('新版職業', $u->profile->job);
        $this->assertSame('台中', $u->profile->live_place, '新版沒動的欄位照舊站更新');
    }

    public function test_email_and_password_untouched_and_suspension_applied(): void
    {
        $u = $this->member(1000703);
        $pw = $u->password;
        $this->export(1000703, ['email' => 'changed@example.com', 'status' => -1]);
        $this->run_();
        $u->refresh();
        $this->assertSame('m1000703@example.com', $u->email);
        $this->assertSame($pw, $u->password);
        $this->assertNotNull($u->suspended_at);
    }

    public function test_without_flag_existing_members_unchanged(): void
    {
        $u = $this->member(1000704);
        $this->export(1000704);
        $this->artisan('legacy:import-export', ['dir' => $this->dir])->assertSuccessful();
        $this->assertSame('舊名', $u->fresh()->name);
    }

    // 舊站先註冊、被同步之後才做手機認證：新版沒有任何手機資料 → 補上（Asana 1221213667624617）
    public function test_phone_verified_later_on_legacy_is_filled_when_new_site_has_none(): void
    {
        $u = $this->member(1000711);
        $u->forceFill(['phone' => null, 'phone_verified_at' => null])->save();
        $this->export(1000711, ['phone' => ['country_code' => '886', 'mobile' => '0912345678', 'verified_at' => now()->subHour()->format('Y-m-d H:i:s')]]);
        $this->run_();
        $u->refresh();
        $this->assertSame('0912345678', $u->phone);
        $this->assertNotNull($u->phone_verified_at);
        $this->assertTrue(User::whereKey($u->id)->phoneVerified()->exists(), '補上之後「認識朋友」的手機條件成立');
    }

    public function test_phone_not_overwritten_when_new_site_already_has_phone_data(): void
    {
        $verified = $this->member(1000712);
        $verified->forceFill(['phone' => '0922222222', 'phone_verified_at' => now()->subDay()])->save();
        $manual = $this->member(1000713);
        $manual->forceFill(['phone' => null, 'phone_verified_at' => now()->subDay(), 'phone_manual_at' => now()->subDay()])->save();
        $legacyPhone = ['country_code' => '886', 'mobile' => '0912345678', 'verified_at' => now()->subHour()->format('Y-m-d H:i:s')];
        foreach ([1000712, 1000713] as $lid) {
            $this->export($lid, ['phone' => $legacyPhone]);
            $this->run_();
        }
        $this->assertSame('0922222222', $verified->refresh()->phone, '新版自己認證過的號碼不蓋');
        $this->assertNull($manual->refresh()->phone, '後台手動通過的不蓋');
    }

    public function test_phone_not_filled_when_unverified_on_legacy_missing_key_or_taken(): void
    {
        $a = $this->member(1000714);
        $a->forceFill(['phone' => null, 'phone_verified_at' => null])->save();
        $this->export(1000714, ['phone' => ['country_code' => '886', 'mobile' => '0912345678', 'verified_at' => '0000-00-00 00:00:00']]);
        $this->run_();
        $this->assertNull($a->refresh()->phone_verified_at, '舊站沒認證過：不補');

        $this->export(1000714); // 匯出檔沒有 phone 欄位
        $this->run_();
        $this->assertNull($a->refresh()->phone_verified_at, '沒有 phone 欄位：不補（增量不假設已認證）');

        User::factory()->create(['phone' => '0933333333']);
        $this->export(1000714, ['phone' => ['country_code' => '886', 'mobile' => '0933333333', 'verified_at' => now()->subHour()->format('Y-m-d H:i:s')]]);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--update-from-legacy' => true])
            ->expectsOutputToContain('沒有補的 1 位')->assertSuccessful();
        $this->assertNull($a->refresh()->phone, '同一支手機已經在別的帳號：不補');
    }

    // 小雙 12/23 PR #34：每日增量同步不可以把拆好的最愛經文蓋回舊站整串（個人頁出處會印兩次）
    public function test_legacy_verse_is_split_on_sync_and_not_reverted(): void
    {
        DB::table('bible_verses')->insert(['book' => \App\Support\Bible::bookNumber('傳道書'), 'chapter' => 8, 'verse' => 15, 'text' => '我就稱讚快樂。']);
        $u = $this->member(1000731);
        // 已經被 profiles:split-legacy-verse 拆好的狀態
        Profile::whereKey($u->id)->update(['verse_book' => '傳道書', 'verse_chapter' => 8, 'verse_verse' => 15, 'verse_text' => '我就稱讚快樂。']);
        $this->export(1000731, ['legacy_profile' => ['bible' => '我就稱讚快樂。(傳道書 8:15)']]);
        $this->run_();
        $this->run_(); // 每天跑：第二次也一樣
        $p = Profile::find($u->id);
        $this->assertSame(['傳道書', 8, 15, '我就稱讚快樂。'], [$p->verse_book, (int) $p->verse_chapter, (int) $p->verse_verse, $p->verse_text]);
        $html = $this->actingAs($u)->get(route('members.show', ['user' => $u, 'tab' => 'intro']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '傳道書 8:15'), '出處只出現一次');
    }

    public function test_legacy_verse_sync_splits_new_unsplit_and_clears_ref_when_unparsable(): void
    {
        DB::table('bible_verses')->insert(['book' => \App\Support\Bible::bookNumber('列王紀上'), 'chapter' => 3, 'verse' => 9, 'text' => '所以求你賜我智慧。']);
        $a = $this->member(1000732); // 還沒拆過的舊格式
        $this->export(1000732, ['legacy_profile' => ['bible' => '所以求你賜我智慧。（列王記上 3：9）']]);
        $this->run_();
        $pa = Profile::find($a->id);
        $this->assertSame(['列王紀上', 3, 9, '所以求你賜我智慧。'], [$pa->verse_book, (int) $pa->verse_chapter, (int) $pa->verse_verse, $pa->verse_text]);

        // 舊站改成拆不出來的寫法：只放文字、舊的書卷章節清掉（不留跟文字對不上的出處）
        $this->export(1000732, ['legacy_profile' => ['bible' => '自己寫的一段話']]);
        $this->run_();
        $pa = Profile::find($a->id);
        $this->assertSame(['', null, null, '自己寫的一段話'], [$pa->verse_book, $pa->verse_chapter, $pa->verse_verse, $pa->verse_text]);
    }

    public function test_verse_member_set_in_new_site_wins_over_legacy(): void
    {
        DB::table('bible_verses')->insert(['book' => \App\Support\Bible::bookNumber('傳道書'), 'chapter' => 8, 'verse' => 15, 'text' => '我就稱讚快樂。']);
        $u = $this->member(1000733);
        $this->actingAs($u);
        $u->profile->update(['verse_book' => '創世記', 'verse_chapter' => 1, 'verse_verse' => 1, 'verse_text' => '起初，神創造天地。']);
        auth()->logout();
        $this->export(1000733, ['legacy_profile' => ['bible' => '我就稱讚快樂。(傳道書 8:15)']]);
        $this->run_();
        $p = Profile::find($u->id);
        $this->assertSame(['創世記', 1, 1, '起初，神創造天地。'], [$p->verse_book, (int) $p->verse_chapter, (int) $p->verse_verse, $p->verse_text]);
    }

    // 小布 12/23：會員在新站只改了節，舊站又換了另一卷 → 四欄都留新站的，不拼成對不上的一組
    public function test_verse_fields_protected_as_a_group(): void
    {
        DB::table('bible_verses')->insert([
            ['book' => \App\Support\Bible::bookNumber('傳道書'), 'chapter' => 8, 'verse' => 15, 'text' => '我就稱讚快樂。'],
            ['book' => \App\Support\Bible::bookNumber('傳道書'), 'chapter' => 8, 'verse' => 16, 'text' => '我專心求智慧。'],
            ['book' => \App\Support\Bible::bookNumber('列王紀上'), 'chapter' => 3, 'verse' => 9, 'text' => '所以求你賜我智慧。'],
        ]);
        $u = $this->member(1000734);
        Profile::whereKey($u->id)->update(['verse_book' => '傳道書', 'verse_chapter' => 8, 'verse_verse' => 15, 'verse_text' => '我就稱讚快樂。']);
        $this->actingAs($u);
        Profile::find($u->id)->update(['verse_verse' => 16, 'verse_text' => '我專心求智慧。']); // 只改節
        auth()->logout();
        $this->export(1000734, ['legacy_profile' => ['bible' => '所以求你賜我智慧。(列王記上 3:9)']]);
        $this->run_();
        $p = Profile::find($u->id);
        $this->assertSame(['傳道書', 8, 16, '我專心求智慧。'], [$p->verse_book, (int) $p->verse_chapter, (int) $p->verse_verse, $p->verse_text]);
    }
}
