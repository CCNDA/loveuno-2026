<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use App\Support\LegacyText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 回寫舊站的換行要跟舊站自己存的一樣（member/write_diary.php 56 行、profile1.php 147 行：CRLF 整個換成 <br>）。
// 原本 nl2br 留著換行（<br>\n），反向匯出（tools/legacy_export_content.php 的 legacy_text）把 <br> 再變換行 → 來回一趟換行加倍。
class PushLegacyOutboxNewlineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true]);
        $base = config('database.connections.' . config('database.default'));
        config(['database.connections.legacy' => array_merge($base, ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci', 'strict' => false])]);
        DB::purge('legacy');
        $l = DB::connection('legacy');
        foreach (['basic', 'profile', 'diary'] as $t) $l->statement("DROP TABLE IF EXISTS `{$t}`");
        $l->statement('CREATE TABLE basic (id INT PRIMARY KEY, email VARCHAR(50), password VARCHAR(50), nickname VARCHAR(20), status INT, modify_date TIMESTAMP NULL) CHARSET utf8mb3');
        $l->statement('CREATE TABLE profile (id INT PRIMARY KEY, sex VARCHAR(2), birthday DATE NULL, live_place VARCHAR(20), church VARCHAR(100), church_show TINYINT, job VARCHAR(20), intro TEXT, '
            . "hope_sex CHAR(20) NOT NULL DEFAULT '', hope_marriage CHAR(20) NOT NULL DEFAULT '', hope_religion CHAR(20) NOT NULL DEFAULT '', hope_live_place CHAR(20) NOT NULL DEFAULT '', "
            . 'hope_age1 INT NOT NULL DEFAULT 0, hope_age2 INT NOT NULL DEFAULT 0, hope_height1 INT NOT NULL DEFAULT 0, hope_height2 INT NOT NULL DEFAULT 0, hope_weight1 INT NOT NULL DEFAULT 0, hope_weight2 INT NOT NULL DEFAULT 0) CHARSET utf8mb3');
        $l->statement('CREATE TABLE diary (id INT AUTO_INCREMENT PRIMARY KEY, ownerid INT, subject VARCHAR(100), content TEXT, date DATE, status INT, pic VARCHAR(100), is_r2 TINYINT) CHARSET utf8mb3');
    }

    protected function tearDown(): void
    {
        $l = DB::connection('legacy');
        foreach (['basic', 'profile', 'diary'] as $t) $l->statement("DROP TABLE IF EXISTS `{$t}`");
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

    // 反向匯出的 legacy_text：直接從 tools/legacy_export_content.php 抽出來跑，免得測試裡的副本跟正式匯出走樣
    private static function legacyText(string $s): string
    {
        static $fn = null;
        if ($fn === null) {
            $src = file_get_contents(base_path('tools/legacy_export_content.php'));
            preg_match('/function legacy_text\(\?string \$s\): string\s*\{.*?\n\}/s', $src, $m);
            self::assertNotEmpty($m, '找不到 legacy_text');
            $body = preg_replace('/^function legacy_text/', 'function lu_test_legacy_text_' . bin2hex(random_bytes(4)), $m[0]);
            preg_match('/function (lu_test_legacy_text_[0-9a-f]+)/', $body, $n);
            eval($body);
            $fn = $n[1];
        }

        return $fn($s);
    }

    public function test_legacy_html_matches_old_site_storage(): void
    {
        $f = fn ($s) => \App\Console\Commands\PushLegacyOutbox::legacyHtml($s);
        $this->assertSame('第一行<br>第二行', $f("第一行\n第二行"));
        $this->assertSame('a<br>b<br>c<br>d', $f("a\r\nb\rc\nd"), 'CRLF、CR、LF 都只變一個 <br>');
        $this->assertSame('a<br><br><br>b', $f("a\n\n\nb"), '多個空行照數量保留');
        $this->assertStringNotContainsString("\n", $f("x\r\n\r\ny"), '跟舊站一樣不留換行');
        $this->assertSame('&lt;b&gt; &amp; □', $f("<b> & \u{1F600}"));
    }

    public function test_diary_round_trip_keeps_line_breaks(): void
    {
        $u = $this->legacyMember(1000901);
        $body = "第一段第一行\r\n第一段第二行\r\n\r\n\r\n第二段 & <i>引號\"q\"</i>\n\n結尾";
        $d = Diary::forceCreate(['user_id' => $u->id, 'title' => '換行測試', 'body' => $body, 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $d->refresh();
        $stored = DB::connection('legacy')->table('diary')->where('id', $d->legacy_id)->value('content');
        $this->assertStringNotContainsString("\n", $stored);
        $this->assertSame(substr_count(str_replace("\r\n", "\n", $body), "\n"), substr_count($stored, '<br>'));

        // 反向：舊站 → 匯出（legacy_text）→ 匯入（ImportLegacyContent 只 trim）＝原文（換行統一成 \n）
        $back = trim(self::legacyText($stored));
        $this->assertSame(str_replace("\r\n", "\n", $body), $back, '來回一趟不加倍');
        // 會員在舊站 member/edit_diary.php 打開再存：294 行 <br> → CRLF 放進 textarea（瀏覽器送回 CRLF），81 行 CRLF → <br>；
        // 只存 <br> 才不會每編一次多一行（小布 12/24 emoji 審查 1a2a3c023ae30501）
        $editedOnOld = str_replace("\r\n", '<br>', str_replace("\n", "\r\n", str_replace("\r\n", "\n", str_replace('<br>', "\r\n", $stored))));
        $this->assertSame($stored, $editedOnOld, '舊站編輯再存一次不變');
        // 再來回一次也一樣（同步每輪不會越來越多）
        $d->update(['body' => $back]);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $again = DB::connection('legacy')->table('diary')->where('id', $d->legacy_id)->value('content');
        $this->assertSame($stored, $again);
        $this->assertSame($back, trim(self::legacyText($again)));
    }

    public function test_intro_round_trip_keeps_line_breaks(): void
    {
        $u = $this->legacyMember(1000902);
        $intro = "我是誰\r\n\r\n喜歡讀經\n也喜歡唱詩";
        $u->profile->update(['intro' => $intro]);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $stored = DB::connection('legacy')->table('profile')->where('id', 1000902)->value('intro');
        $this->assertSame('我是誰<br><br>喜歡讀經<br>也喜歡唱詩', $stored);
        // 匯入自我介紹走 LegacyText::plain
        $this->assertSame(str_replace("\r\n", "\n", $intro), LegacyText::plain($stored));
    }
}
