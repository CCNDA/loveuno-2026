<?php

namespace Tests\Feature;

use App\Console\Commands\PushLegacyOutbox;
use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../Fixtures/legacy_emoji_decode.php';

// 回寫舊站：日記內文的 emoji 改存舊站 emoji_lib 編碼，不再變 □（Asana 1221797130725211）
// 舊站表照 PushLegacyOutboxTest 另建一份 utf8mb3；解碼用舊站 emoji_decode 原樣複製（tests/Fixtures/legacy_emoji_decode.php）
class PushLegacyOutboxEmojiTest extends TestCase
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

    private function diaryOnLegacy(User $u, string $title, string $body): object
    {
        $d = Diary::forceCreate(['user_id' => $u->id, 'title' => $title, 'body' => $body, 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $this->assertSame('sent', DB::table('legacy_outbox')->where('model', 'Diary')->where('record_id', (string) $d->id)->value('status'));
        $d->refresh();

        return DB::connection('legacy')->table('diary')->where('id', $d->legacy_id)->first();
    }

    // 舊站 show_diary.php 顯示＝emoji_decode；反向匯出 legacy_text()＝emoji_decode → <br> 換行 → 實體還原 → 去 \r
    private static function legacyText(string $stored): string
    {
        $s = legacy_fixture_emoji_decode($stored);
        $s = preg_replace('#<br\s*/?>#i', "\n", $s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_replace("\r", '', $s);
    }

    // 把 emoji 編碼（代理字元對）拿掉，剩下的內容不該再有反斜線
    private static function stripPairs(string $s): string
    {
        return preg_replace('/\\\\u[dD][89abAB][0-9a-f]{2}\\\\u[dD][c-fC-F][0-9a-f]{2}/', '', $s);
    }

    public function test_emoji_encoded_like_legacy_emoji_lib(): void
    {
        $this->assertSame('a\ud83d\ude00b', PushLegacyOutbox::legacyEmoji('a😀b'));
        $this->assertSame('\ud83d\udc4d\ud83c\udffd', PushLegacyOutbox::legacyEmoji('👍🏽'));
        // 3 位元組（❤ U+2764、變體選擇符 U+FE0F、ZWJ U+200D）utf8mb3 存得下，原樣不轉
        $this->assertSame("❤\u{FE0F}", PushLegacyOutbox::legacyEmoji("❤\u{FE0F}"));
        $this->assertSame('中文，。「」', PushLegacyOutbox::legacyEmoji('中文，。「」'));
        $this->assertSame('', PushLegacyOutbox::legacyEmoji(null));
        // 跟舊站 emoji_encode 用的 json_encode 編法一致（小寫十六進位、代理字元對）
        foreach (['😀', '🙏', '🇹🇼', '𠀀'] as $c) {
            $this->assertSame(trim(json_encode($c), '"'), PushLegacyOutbox::legacyEmoji($c));
        }
    }

    public function test_diary_emoji_survive_legacy_round_trip(): void
    {
        $u = $this->legacyMember(1000601);
        $bodies = [
            '今天很開心😀🙏',
            "家人👨\u{200D}👩\u{200D}👧 讚👍🏽 國旗🇹🇼 數字1\u{FE0F}\u{20E3} 愛心❤\u{FE0F}",
            "第一行😀\r\n第二行🙏\n第三行",
            '<b>粗😀</b> & "引號" \'單引號\'',
            '新版表情[lu:obj-dove]照舊是代碼😀',
            '罕用字𠀀𪚥',
            // 會員自己打的反斜線（小布 12/24 審 71d0ada 需修）：舊站 emoji_decode 不可以把它們當編碼解
            'x\\u4e2dy',
            'x\\ud83d\\ude00y',
            'C:\\資料\\備份',
            '\\😀 結尾反斜線\\',
            '\\u003cb\\u003e粗\\u003c/b\\u003e',
        ];
        foreach ($bodies as $i => $body) {
            $row = $this->diaryOnLegacy($u, "標題{$i}", $body);
            $this->assertDoesNotMatchRegularExpression('/[\x{10000}-\x{10FFFF}]/u', $row->content, '存進舊站的沒有 4 位元組字元');
            $this->assertStringNotContainsString('□', $row->content, '不再變 □');
            // 舊站顯示（emoji_decode 後直接輸出，&#92; 在瀏覽器是 \）＝e(原文) 換行換成 <br>，emoji 一個不少、反斜線一個不少
            $this->assertSame(str_replace(["\r\n", "\r", "\n"], '<br>', e($body)), str_replace('&#92;', '\\', legacy_fixture_emoji_decode($row->content)), "第 {$i} 篇舊站解碼後一樣");
            // 存進去的 \u 只剩 emoji 代理字元對：不靠舊站解碼器版本（舊站 main 沒有 79e391b 的 ASCII 不解熱修）
            $this->assertStringNotContainsString('\\', self::stripPairs($row->content), "第 {$i} 篇沒有會員自己的反斜線");
            $this->assertSame(str_replace("\r\n", "\n", $body), self::legacyText($row->content), "第 {$i} 篇反向匯出後一樣（含換行，不再加倍；匯出把 CRLF 正規成 LF）");
        }
        // HTML 仍被跳脫：舊站顯示時解碼後也不會變成真的標籤
        $row = DB::connection('legacy')->table('diary')->where('subject', '標題3')->first();
        $this->assertStringContainsString('&lt;b&gt;', legacy_fixture_emoji_decode($row->content));
        $this->assertStringContainsString('[lu:obj-dove]', DB::connection('legacy')->table('diary')->where('subject', '標題4')->value('content'));
    }

    public function test_title_nickname_profile_still_box_because_legacy_does_not_decode_them(): void
    {
        $u = $this->legacyMember(1000602);
        $row = $this->diaryOnLegacy($u, '標題😀', '內文😀');
        $this->assertSame('標題□', $row->subject);
        $this->assertSame('內文\ud83d\ude00', $row->content);

        $u->forceFill(['name' => '小芯😀'])->save();
        $u->profile->update(['intro' => '介紹😀']);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $this->assertSame('小芯□', DB::connection('legacy')->table('basic')->where('id', 1000602)->value('nickname'));
        $this->assertSame('介紹□', DB::connection('legacy')->table('profile')->where('id', 1000602)->value('intro'));
    }

    public function test_update_keeps_encoding_and_retry_dedupe_matches(): void
    {
        $u = $this->legacyMember(1000603);
        $d = Diary::forceCreate(['user_id' => $u->id, 'title' => '重送', 'body' => '內容😀', 'visibility' => 'public', 'published_on' => '2026-12-20']);
        // 第一次送出寫進去了但沒標 sent（模擬重試）：重送要認得同一篇，不多插
        $content = PushLegacyOutbox::legacyContent('內容😀');
        DB::connection('legacy')->table('diary')->insert(['ownerid' => 1000603, 'subject' => '重送', 'content' => $content, 'date' => '2026-12-20', 'status' => 0, 'pic' => '', 'is_r2' => 0]);
        DB::table('legacy_outbox')->where('model', 'Diary')->where('record_id', (string) $d->id)->update(['attempts' => 1]);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $this->assertSame(1, DB::connection('legacy')->table('diary')->where('ownerid', 1000603)->count());

        $d->refresh();
        $d->update(['body' => '改過🙏']);
        $this->artisan('legacy:push-outbox')->assertSuccessful();
        $this->assertSame('改過🙏', self::legacyText(DB::connection('legacy')->table('diary')->where('id', $d->legacy_id)->value('content')));
    }

    public function test_encoded_too_long_falls_back_to_box_and_still_guarded(): void
    {
        $u = $this->legacyMember(1000604);
        // 5461 個 😀：編碼 12 位元組 × 5461 = 65532，剛好放得下 → 保留編碼
        $row = $this->diaryOnLegacy($u, '剛好', str_repeat('😀', 5461));
        $this->assertSame(65532, strlen($row->content));
        $this->assertSame(str_repeat('😀', 5461), self::legacyText($row->content));

        // 再多一個（65544）就放不下：退回 □（以前的行為），寫得進去、不當錯誤
        $row = $this->diaryOnLegacy($u, '多一個', str_repeat('😀', 5462));
        $this->assertSame(str_repeat('□', 5462), $row->content);
        // 退回 □ 要看得見：outbox 備註記原因（小布 12/24 建議 1）；正常編碼的那篇沒有備註
        $note = DB::table('legacy_outbox')->where('model', 'Diary')->where('status', 'sent')->whereNotNull('last_error')->pluck('last_error')->all();
        $this->assertCount(1, $note);
        $this->assertStringContainsString(PushLegacyOutbox::BOXED_NOTE, $note[0]);

        // 編碼放不下、退回 □ 剛好放得下：1 個 😀＋10922 個 "（e() 後 6 位元組）→ 編碼 65544、□ 版 65535
        $row = $this->diaryOnLegacy($u, '退回剛好', '😀' . str_repeat('"', 10922));
        $this->assertSame(65535, strlen($row->content));
        $this->assertStringStartsWith('□&quot;', $row->content);

        // □ 也放不下才照既有檢查擋下、不截斷：2 個 😀＋10922 個 " → □ 版 65538
        $big = Diary::forceCreate(['user_id' => $u->id, 'title' => '太長', 'body' => '😀😀' . str_repeat('"', 10922), 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $this->artisan('legacy:push-outbox')->assertFailed();
        $this->assertStringContainsString('65538', DB::table('legacy_outbox')->where('model', 'Diary')->where('record_id', (string) $big->id)->value('last_error'));
        $this->assertSame(0, DB::connection('legacy')->table('diary')->where('subject', '太長')->count());
    }
}
