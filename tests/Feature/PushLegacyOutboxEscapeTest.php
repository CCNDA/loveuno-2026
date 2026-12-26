<?php

namespace Tests\Feature;

use App\Console\Commands\PushLegacyOutbox;
use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 回寫舊站：標題、暱稱、居住地／教會／職業、希望居住地要做舊站存檔時的三個替換（< → &lt;、> → &gt;、' → ‵），
// 舊站顯示時直接 echo（member/show_diary.php、admin/list_diary.php、h2019/func.php、admin/today_login.php），
// 不換就是儲存型 XSS（Asana 1221843019891172，小秘 12/26 資安初審第 1 項）
class PushLegacyOutboxEscapeTest extends TestCase
{
    use RefreshDatabase;

    private const RAW = "<b>x</b>'y";
    private const STORED = '&lt;b&gt;x&lt;/b&gt;‵y';

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true]);
        $base = config('database.connections.' . config('database.default'));
        config(['database.connections.legacy' => array_merge($base, ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci', 'strict' => false])]);
        DB::purge('legacy');
        $l = DB::connection('legacy');
        foreach (['basic', 'profile', 'diary', 'relationship'] as $t) $l->statement("DROP TABLE IF EXISTS `{$t}`");
        $l->statement('CREATE TABLE basic (id INT PRIMARY KEY, email VARCHAR(50), password VARCHAR(50), nickname VARCHAR(20), status INT, modify_date TIMESTAMP NULL) CHARSET utf8mb3');
        $l->statement('CREATE TABLE profile (id INT PRIMARY KEY, sex VARCHAR(2), birthday DATE NULL, live_place VARCHAR(20), church VARCHAR(100), church_show TINYINT, job VARCHAR(20), intro TEXT, '
            . "hope_sex CHAR(20) NOT NULL DEFAULT '', hope_marriage CHAR(20) NOT NULL DEFAULT '', hope_religion CHAR(20) NOT NULL DEFAULT '', hope_live_place CHAR(20) NOT NULL DEFAULT '', "
            . 'hope_age1 INT NOT NULL DEFAULT 0, hope_age2 INT NOT NULL DEFAULT 0, hope_height1 INT NOT NULL DEFAULT 0, hope_height2 INT NOT NULL DEFAULT 0, hope_weight1 INT NOT NULL DEFAULT 0, hope_weight2 INT NOT NULL DEFAULT 0) CHARSET utf8mb3');
        $l->statement('CREATE TABLE diary (id INT AUTO_INCREMENT PRIMARY KEY, ownerid INT, subject VARCHAR(100), content TEXT, date DATE, status INT, pic VARCHAR(100), is_r2 TINYINT) CHARSET utf8mb3');
        $l->statement('CREATE TABLE relationship (id INT AUTO_INCREMENT PRIMARY KEY, sender INT, sendee INT, relationship INT) CHARSET utf8mb3');
    }

    protected function tearDown(): void
    {
        $l = DB::connection('legacy');
        foreach (['basic', 'profile', 'diary', 'relationship'] as $t) $l->statement("DROP TABLE IF EXISTS `{$t}`");
        parent::tearDown();
    }

    private function legacyMember(int $lid): User
    {
        $u = User::factory()->create(['legacy_id' => $lid]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);
        DB::connection('legacy')->table('basic')->insert(['id' => $lid, 'email' => "m{$lid}@x", 'password' => 'plain', 'nickname' => '舊名', 'status' => 2]);
        DB::connection('legacy')->table('profile')->insert(['id' => $lid, 'sex' => '女', 'birthday' => '1990-05-06', 'live_place' => '台北', 'church' => '', 'church_show' => 0, 'job' => '', 'intro' => '']);
        DB::table('legacy_outbox')->delete();

        return $u;
    }

    private function push(): void
    {
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $this->assertSame(0, DB::table('legacy_outbox')->whereNotIn('status', ['sent', 'skipped'])->count(), '全部送出、沒有錯誤');
    }

    public function test_legacy_text_matches_legacy_save_replacements_and_keeps_emoji_box(): void
    {
        $this->assertSame(self::STORED, PushLegacyOutbox::legacyText(self::RAW));
        $this->assertSame('小芯□&lt;', PushLegacyOutbox::legacyText('小芯😀<'));
        $this->assertSame('', PushLegacyOutbox::legacyText(null));
        $this->assertSame('a&amp;b', PushLegacyOutbox::legacyText('a&amp;b'), '跟舊站一樣只換三個字元，& 不動');
        // 禮物簡訊本來就是這三個替換，兩邊要一致
        $this->assertSame(PushLegacyOutbox::legacyText(self::RAW), PushLegacyOutbox::legacyGiftMessage(self::RAW));
    }

    public function test_nickname_escaped(): void
    {
        $u = $this->legacyMember(1000701);
        $u->forceFill(['name' => "<i>'"])->save();
        $this->push();
        $this->assertSame('&lt;i&gt;‵', DB::connection('legacy')->table('basic')->where('id', 1000701)->value('nickname'));
    }

    public function test_live_place_church_job_escaped(): void
    {
        $u = $this->legacyMember(1000702);
        $u->profile->update(['live_place' => '<s>台北', 'church' => self::RAW, 'job' => "老師'"]);
        $this->push();
        $p = DB::connection('legacy')->table('profile')->where('id', 1000702)->first();
        $this->assertSame(['&lt;s&gt;台北', self::STORED, '老師‵'], [$p->live_place, $p->church, $p->job]);
    }

    public function test_hope_live_place_escaped_and_fits_column(): void
    {
        $this->assertSame(['hope_live_place' => '&lt;b&gt;台中'], PushLegacyOutbox::hopeFields(['pref_place' => '<b>台中', '_changed' => ['pref_place']]));
        $long = PushLegacyOutbox::hopeFields(['pref_place' => str_repeat('<', 20), '_changed' => ['pref_place']])['hope_live_place'];
        $this->assertLessThanOrEqual(20, mb_strlen($long), 'CHAR(20) 放得下');
        $this->assertStringNotContainsString('<', $long);
    }

    public function test_new_diary_title_escaped_on_create_and_update(): void
    {
        $u = $this->legacyMember(1000703);
        $d = Diary::forceCreate(['user_id' => $u->id, 'title' => self::RAW, 'body' => '內容內容內容內容內容內容內容內容內容內容', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->push();
        $lid = (int) $d->fresh()->legacy_id;
        $this->assertGreaterThan(0, $lid);
        $this->assertSame(self::STORED, DB::connection('legacy')->table('diary')->where('id', $lid)->value('subject'));

        $d->update(['title' => "<script>alert('1')</script>"]);
        $this->push();
        $this->assertSame('&lt;script&gt;alert(‵1‵)&lt;/script&gt;', DB::connection('legacy')->table('diary')->where('id', $lid)->value('subject'));
    }

    public function test_imported_legacy_diary_edited_on_new_site_escaped(): void
    {
        $u = $this->legacyMember(1000704);
        $lid = DB::connection('legacy')->table('diary')->insertGetId(['ownerid' => 1000704, 'subject' => '舊標題', 'content' => '舊內容', 'date' => '2026-11-01', 'status' => 0, 'pic' => '', 'is_r2' => 0]);
        DB::table('diaries')->insert(['user_id' => $u->id, 'title' => '舊標題', 'body' => '舊內容', 'visibility' => 'public', 'published_on' => '2026-11-01',
            'legacy_source' => 'diary', 'legacy_id' => $lid, 'created_at' => now(), 'updated_at' => now()]);
        $d = Diary::where('legacy_source', 'diary')->where('legacy_id', $lid)->firstOrFail();
        DB::table('legacy_outbox')->delete();

        $d->update(['title' => self::RAW]);
        $this->push();
        $this->assertSame(1, DB::connection('legacy')->table('diary')->where('ownerid', 1000704)->count(), '改原本那篇，不新增');
        $this->assertSame(self::STORED, DB::connection('legacy')->table('diary')->where('id', $lid)->value('subject'));
    }
}
