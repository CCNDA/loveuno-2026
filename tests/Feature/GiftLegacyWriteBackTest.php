<?php

namespace Tests\Feature;

use App\Console\Commands\ImportLegacyContent;
use App\Console\Commands\PushLegacyOutbox;
use App\Models\Gift;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 送禮回寫舊站（熊叔叔 12/1「送禮也是」，Asana 1221048056233496）
// 舊站 gift 表照 cora-lab loveuno_dev_member 的 SHOW CREATE TABLE 建（MyISAM、utf8mb3，message 是 utf8mb4）
class GiftLegacyWriteBackTest extends TestCase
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
        $l->statement('DROP TABLE IF EXISTS `gift`');
        $l->statement("CREATE TABLE gift (id INT(7) NOT NULL AUTO_INCREMENT PRIMARY KEY, giftid INT(7) NOT NULL DEFAULT 0, sender INT(7) NOT NULL DEFAULT 0, sendee INT(7) NOT NULL DEFAULT 0, "
            . "send_timestamp TIMESTAMP NOT NULL DEFAULT '0000-00-00 00:00:00', open_timestamp TIMESTAMP NOT NULL DEFAULT '0000-00-00 00:00:00', send_date DATE NOT NULL DEFAULT '0000-00-00', "
            . 'open INT(1) NOT NULL DEFAULT 0, message TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL) ENGINE=MyISAM CHARSET utf8mb3');
    }

    protected function tearDown(): void
    {
        DB::connection('legacy')->statement('DROP TABLE IF EXISTS `gift`');
        parent::tearDown();
    }

    private function member(?int $lid, string $gender = '女'): User
    {
        $u = User::factory()->create(['legacy_id' => $lid]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    private function send(User $from, User $to, int $item, string $msg = ''): Gift
    {
        $g = new Gift;
        $g->forceFill(['sender_id' => $from->id, 'recipient_id' => $to->id, 'item' => $item, 'message' => $msg, 'sent_on' => now()->toDateString()])->save();

        return $g;
    }

    private function push(): void
    {
        $this->artisan('legacy:push-outbox')->assertSuccessful();
    }

    public function test_new_gift_written_to_legacy_and_legacy_id_saved(): void
    {
        $a = $this->member(2000001);
        $b = $this->member(2000002, '男');
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 7, "謝謝<你>的'鼓勵'🙂");
        $this->push();

        $rows = DB::connection('legacy')->table('gift')->get();
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame(13, (int) $r->giftid, '新 7 → 舊 13（2×7−1）');
        $this->assertSame(2000001, (int) $r->sender);
        $this->assertSame(2000002, (int) $r->sendee);
        $this->assertSame(0, (int) $r->open, '不是好人卡');
        $this->assertSame(now()->toDateString(), $r->send_date);
        $this->assertLessThan(180, abs(\Illuminate\Support\Carbon::parse($r->send_timestamp, 'Asia/Taipei')->diffInSeconds(now('Asia/Taipei'))), '台北時間字串');
        $this->assertSame('謝謝&lt;你&gt;的‵鼓勵‵□', $r->message, '照舊站 gift.php 的存法；legacy 連線 utf8mb3，emoji 換□（不換會變 ????）');
        $this->assertSame((int) $r->id, (int) DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertSame(0, DB::table('legacy_outbox')->where('status', 'pending')->count());
    }

    public function test_round_trip_item_mapping_is_stable(): void
    {
        foreach (range(1, 12) as $n) {
            $old = PushLegacyOutbox::legacyGiftId($n);
            $this->assertSame($n, ImportLegacyContent::giftItem($old), "新 {$n} → 舊 {$old} → 新");
        }
    }

    public function test_opened_refund_and_hide_are_not_written_back(): void
    {
        $a = $this->member(2000011);
        $b = $this->member(2000012);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 1);
        $this->push();
        $g->refresh();
        $g->forceFill(['opened_at' => now(), 'refunded_at' => now(), 'recipient_deleted_at' => now()])->save();
        $this->assertSame(0, DB::table('legacy_outbox')->where('model', 'Gift')->where('action', 'updated')->count(), '更新一律不排回寫');
        $this->push();
        $this->assertSame(0, (int) DB::connection('legacy')->table('gift')->value('open'), '看過／退回不會變成好人卡');
    }

    public function test_new_only_account_skipped(): void
    {
        $a = $this->member(2000021);
        $b = $this->member(null);
        DB::table('legacy_outbox')->delete();
        $this->send($a, $b, 2);
        $this->push();
        $this->assertSame(0, DB::connection('legacy')->table('gift')->count());
        $this->assertSame('skipped', DB::table('legacy_outbox')->where('model', 'Gift')->value('status'));
    }

    public function test_points_not_touched_on_legacy(): void
    {
        // 舊站沒有 coin 表也能送：回寫只碰 gift 表（積點只在新版帳本，見 PushLegacyOutbox 註解）
        $a = $this->member(2000031);
        $b = $this->member(2000032);
        DB::table('legacy_outbox')->delete();
        $this->send($a, $b, 3);
        $this->push();
        $this->assertSame(1, DB::connection('legacy')->table('gift')->count());
    }

    public function test_retry_reuses_existing_legacy_row(): void
    {
        $a = $this->member(2000041);
        $b = $this->member(2000042);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 5);
        // 上一次 insert 成功、存回編號之前出錯：舊站已經有一筆、新版 legacy_id 還是空的、attempts 已經 1
        DB::connection('legacy')->table('gift')->insert(['giftid' => 9, 'sender' => 2000041, 'sendee' => 2000042, 'send_timestamp' => now('Asia/Taipei')->format('Y-m-d H:i:s'), 'send_date' => now()->toDateString(), 'message' => '']);
        DB::table('legacy_outbox')->where('model', 'Gift')->update(['attempts' => 1]);
        $this->push();
        $this->assertSame(1, DB::connection('legacy')->table('gift')->count(), '不重複新增');
        $this->assertNotNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $a = $this->member(2000051);
        $b = $this->member(2000052);
        DB::table('legacy_outbox')->delete();
        $this->send($a, $b, 4);
        $this->artisan('legacy:push-outbox', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::connection('legacy')->table('gift')->count());
        $this->assertSame('pending', DB::table('legacy_outbox')->where('model', 'Gift')->value('status'));
    }
}
