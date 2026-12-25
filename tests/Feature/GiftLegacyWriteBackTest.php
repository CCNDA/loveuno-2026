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
        PushLegacyOutbox::$flockUsing = null;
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

    // 積點結轉（大沈退回第 4 點）：舊站餘額 100 → 新版送禮扣 3 → 回寫（舊站不扣）→ 再同步一次舊站餘額（還是 100）
    // 新版要是 97：結轉那一筆被改回 100、新版自己的 −3 照留，不會變 94（扣兩次）也不會變 100（扣的被蓋掉）
    public function test_points_carry_sync_after_writeback_not_double_deducted(): void
    {
        $a = $this->member(2000035);
        $b = $this->member(2000036);
        \App\Console\Commands\ImportLegacyExport::syncLegacyPoints($a->id, 100);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 3);
        \App\Support\Points::spend($a, 'gift', 'gift:' . $g->id, '送禮物');
        $this->assertSame(97, (int) $a->fresh()->points);
        $this->push();
        \App\Console\Commands\ImportLegacyExport::syncLegacyPoints($a->id, 100); // 舊站沒被扣 → 同步回來的餘額還是 100
        $this->assertSame(97, (int) $a->fresh()->points);
        $this->assertSame(1, DB::table('point_transactions')->where('user_id', $a->id)->where('type', 'legacy_carry')->count());
        $this->assertSame(100, (int) DB::table('point_transactions')->where('user_id', $a->id)->where('type', 'legacy_carry')->value('amount'));
    }

    // 新版這份換算後寫進舊站的樣子（跟 PushLegacyOutbox 同一套換算）
    private function legacyRowOf(Gift $g, array $override = []): array
    {
        $g->refresh();

        return $override + [
            'giftid' => PushLegacyOutbox::legacyGiftId((int) $g->item),
            'sender' => (int) DB::table('users')->where('id', $g->sender_id)->value('legacy_id'),
            'sendee' => (int) DB::table('users')->where('id', $g->recipient_id)->value('legacy_id'),
            'send_timestamp' => \Illuminate\Support\Carbon::parse($g->getRawOriginal('created_at'), config('app.timezone'))->setTimezone('Asia/Taipei')->format('Y-m-d H:i:s'),
            'send_date' => $g->sent_on->toDateString(),
            'message' => PushLegacyOutbox::legacyGiftMessage($g->message),
        ];
    }

    private function outbox(): object
    {
        return DB::table('legacy_outbox')->where('model', 'Gift')->first();
    }

    private function pushExpectManual(): void
    {
        $this->artisan('legacy:push-outbox')->assertFailed();
    }

    // 大沈 12/22 退回的情境（異文）：舊站同日同雙方同品項已有簡訊甲，新版簡訊乙第一次寫入前失敗、attempts=1 重送
    // 原本會綁到甲、報「新增」，乙沒寫進去 → 現在要轉人工，甲不動、不綁、不新增
    public function test_retry_with_different_message_goes_manual_not_bound(): void
    {
        $a = $this->member(2000041);
        $b = $this->member(2000042);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 5, '簡訊乙');
        $oldId = DB::connection('legacy')->table('gift')->insertGetId($this->legacyRowOf($g, ['message' => '簡訊甲']));
        DB::table('legacy_outbox')->where('model', 'Gift')->update(['attempts' => 1]);
        $this->pushExpectManual();

        $this->assertSame(1, DB::connection('legacy')->table('gift')->count(), '不自動新增第二份（舊站一對一天一份）');
        $this->assertSame('簡訊甲', DB::connection('legacy')->table('gift')->where('id', $oldId)->value('message'), '甲不動');
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'), '不綁到甲');
        $o = $this->outbox();
        $this->assertSame('failed', $o->status, '轉人工：不再自動重試');
        $this->assertStringStartsWith('轉人工：', $o->last_error);
        $this->assertStringContainsString("gift#{$oldId}", $o->last_error);
        $this->assertStringContainsString('簡訊', $o->last_error);
        $this->assertStringNotContainsString('簡訊甲', $o->last_error, '不寫簡訊內容');
        $this->assertStringNotContainsString('簡訊乙', $o->last_error);
    }

    // 同文：舊站那筆跟新版換算後三項都一樣（品項、簡訊、台北送出時間）→ 是上次寫進去的那筆，沿用、不重複
    public function test_retry_with_identical_row_binds_without_duplicate(): void
    {
        $a = $this->member(2000043);
        $b = $this->member(2000044, '男');
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 5, "同一則<簡訊>'");
        $oldId = DB::connection('legacy')->table('gift')->insertGetId($this->legacyRowOf($g));
        DB::table('legacy_outbox')->where('model', 'Gift')->update(['attempts' => 1]);
        $this->push();

        $this->assertSame(1, DB::connection('legacy')->table('gift')->count(), '不重複新增');
        $this->assertSame($oldId, (int) DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertSame('sent', $this->outbox()->status);
    }

    // 寫入後中斷重送：真的跑一次寫進舊站，再把狀態退回「insert 成功、存回編號前斷掉」
    // attempts=1（出例外）和 attempts=0（程序被砍、連 attempts 都沒加）兩種都要沿用同一筆
    public function test_interrupted_after_insert_retry_binds_same_row(): void
    {
        foreach ([1, 0] as $i => $attempts) {
            $a = $this->member(2000045 + 2 * $i);
            $b = $this->member(2000046 + 2 * $i);
            DB::table('legacy_outbox')->delete();
            $g = $this->send($a, $b, 12, "第{$i}次🙂");
            $this->push();
            $first = (int) DB::table('gifts')->where('id', $g->id)->value('legacy_id');
            $this->assertGreaterThan(0, $first);
            DB::table('gifts')->where('id', $g->id)->update(['legacy_id' => null]);
            DB::table('legacy_outbox')->where('model', 'Gift')->update(['status' => 'pending', 'attempts' => $attempts, 'sent_at' => null]);
            $this->push();

            $this->assertSame(1, DB::connection('legacy')->table('gift')->where('sender', $a->legacy_id)->count(), "attempts={$attempts}：不重複新增");
            $this->assertSame($first, (int) DB::table('gifts')->where('id', $g->id)->value('legacy_id'), "attempts={$attempts}：綁回同一筆");
        }
    }

    // 時間或品項不同、已經是別的新版禮物、舊站同一天不只一筆 → 一律轉人工
    public function test_other_conflicts_go_manual(): void
    {
        $cases = [
            '送出時間' => fn (Gift $g) => [$this->legacyRowOf($g, ['send_timestamp' => \Illuminate\Support\Carbon::parse($this->legacyRowOf($g)['send_timestamp'])->subMinute()->format('Y-m-d H:i:s')])],
            '品項' => fn (Gift $g) => [$this->legacyRowOf($g, ['giftid' => PushLegacyOutbox::legacyGiftId((int) $g->item) + 1])],
            '份（' => fn (Gift $g) => [$this->legacyRowOf($g), $this->legacyRowOf($g)],
        ];
        $k = 0;
        foreach ($cases as $why => $rows) {
            $a = $this->member(2000061 + 2 * $k);
            $b = $this->member(2000062 + 2 * $k);
            $k++;
            DB::table('legacy_outbox')->delete();
            $g = $this->send($a, $b, 3, '一樣的簡訊');
            foreach ($rows($g) as $row) {
                DB::connection('legacy')->table('gift')->insert($row);
            }
            $before = DB::connection('legacy')->table('gift')->count();
            $this->pushExpectManual();
            $this->assertSame($before, DB::connection('legacy')->table('gift')->count(), "{$why}：不新增");
            $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'), "{$why}：不綁");
            $this->assertSame('failed', $this->outbox()->status, $why);
            $this->assertStringContainsString($why, $this->outbox()->last_error);
        }

        // 舊站那筆已經是另一份新版禮物（例如舊站送的、已匯入）→ 不能再綁
        $a = $this->member(2000071);
        $b = $this->member(2000072);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 3, '一樣的簡訊');
        $oldId = DB::connection('legacy')->table('gift')->insertGetId($this->legacyRowOf($g));
        $other = $this->send($b, $a, 3);
        DB::table('gifts')->where('id', $other->id)->update(['legacy_id' => $oldId]);
        DB::table('legacy_outbox')->where('record_id', (string) $other->id)->delete();
        $this->pushExpectManual();
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertStringContainsString('已經是新版禮物', $this->outbox()->last_error);
    }

    // 轉人工的那筆擋住同一筆後面排的（failed 要人處理後才放行），別的禮物照送
    public function test_manual_row_does_not_block_other_gifts(): void
    {
        $a = $this->member(2000081);
        $b = $this->member(2000082);
        $c = $this->member(2000083);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 1, '乙');
        DB::connection('legacy')->table('gift')->insert($this->legacyRowOf($g, ['message' => '甲']));
        $h = $this->send($a, $c, 2, '丙');
        $this->pushExpectManual();
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertNotNull(DB::table('gifts')->where('id', $h->id)->value('legacy_id'), '另一份照常寫進去');
    }

    // 性別分組（大沈退回第 3 點）：舊站 1–12「送女生」、13–24「送男生」（member/gift.php 依收禮人性別列出可選的）。
    // 匯入二換一 → 新 1–6 全部來自送女生組、7–12 全部來自送男生組；回寫 2n−1 留在同一組、同一張圖，跟收禮人性別無關
    public function test_gender_group_follows_picture_not_recipient(): void
    {
        foreach (range(1, 24) as $old) {
            $n = ImportLegacyContent::giftItem($old);
            $this->assertSame($old <= 12, $n <= 6, "舊 {$old} → 新 {$n}：同一組");
        }
        foreach (range(1, 12) as $n) {
            $old = PushLegacyOutbox::legacyGiftId($n);
            $this->assertSame($n <= 6, $old <= 12, "新 {$n} → 舊 {$old}：回到同一組");
            $this->assertContains($old, [2 * $n - 1, 2 * $n], "新 {$n} → 舊 {$old}：是匯入成新 {$n} 的那兩張圖之一");
        }

        // 實際寫一次：女生收 7 號（送男生組的圖）、男生收 2 號（送女生組的圖）→ 照圖取號、不換組
        $a = $this->member(2000091);
        $f = $this->member(2000092, '女');
        $m = $this->member(2000093, '男');
        DB::table('legacy_outbox')->delete();
        $this->send($a, $f, 7);
        $this->send($a, $m, 2);
        $this->push();
        $this->assertSame(13, (int) DB::connection('legacy')->table('gift')->where('sendee', 2000092)->value('giftid'));
        $this->assertSame(3, (int) DB::connection('legacy')->table('gift')->where('sendee', 2000093)->value('giftid'));
    }

    // 並發（小布 12/23）：另一支正在跑（鎖被佔住）→ 這支什麼都不寫、不改 outbox、回 0
    public function test_locked_by_another_run_writes_nothing(): void
    {
        $a = $this->member(2000101);
        $b = $this->member(2000102);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 6, '鎖');
        $fh = fopen(PushLegacyOutbox::lockPath(), 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB), '測試先佔住鎖');
        try {
            $this->artisan('legacy:push-outbox')->expectsOutputToContain('正在跑')->assertSuccessful();
            $this->assertSame(0, DB::connection('legacy')->table('gift')->count(), '舊站沒寫');
            $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
            $o = $this->outbox();
            $this->assertSame('pending', $o->status);
            $this->assertSame(0, (int) $o->attempts);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->push(); // 鎖放掉之後照常寫
        $this->assertSame(1, DB::connection('legacy')->table('gift')->count());
    }

    // 大沈 12/24：fopen 成功、flock 回 false 但 would_block=0（不是被佔住）→ 不能當「另一支在跑」回 0，要 🔴、回 4、什麼都不寫
    public function test_flock_fails_without_would_block_exits_4_and_writes_nothing(): void
    {
        $a = $this->member(2000111);
        $b = $this->member(2000112);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 6, '鎖失敗');
        PushLegacyOutbox::$flockUsing = function ($fh, &$wouldBlock) {
            $wouldBlock = 0;

            return false;
        };
        try {
            $this->artisan('legacy:push-outbox')->expectsOutputToContain('上鎖失敗')->assertExitCode(PushLegacyOutbox::EXIT_LOCK_UNAVAILABLE);
        } finally {
            PushLegacyOutbox::$flockUsing = null;
        }
        $this->assertSame(0, DB::connection('legacy')->table('gift')->count(), '舊站沒寫');
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $o = $this->outbox();
        $this->assertSame('pending', $o->status);
        $this->assertSame(0, (int) $o->attempts);
        $this->push(); // 替身拿掉就恢復
        $this->assertSame(1, DB::connection('legacy')->table('gift')->count());
    }

    // 同一個替身、would_block=1（真的被佔住）→ 照舊跳過、回 0、什麼都不寫
    public function test_flock_would_block_skips_with_exit_0(): void
    {
        $a = $this->member(2000113);
        $b = $this->member(2000114);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 6, '鎖忙');
        PushLegacyOutbox::$flockUsing = function ($fh, &$wouldBlock) {
            $wouldBlock = 1;

            return false;
        };
        try {
            $this->artisan('legacy:push-outbox')->expectsOutputToContain('正在跑')->assertSuccessful();
        } finally {
            PushLegacyOutbox::$flockUsing = null;
        }
        $this->assertSame(0, DB::connection('legacy')->table('gift')->count(), '舊站沒寫');
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertSame('pending', $this->outbox()->status);
    }

    // 自己不算「已被綁走」：另一支先寫好、存回編號後，這支（手上還是舊快照）核對到的是自己綁的那筆 → 沿用，不報假的轉人工
    // 鎖檔開不了（例：sudo 跑過變 root 擁有）→ 印 🔴、結束碼 4、什麼都不寫（小布 12/23 複審；beta-sync.sh 看到 4 就 exit 1）
    public function test_lock_file_unopenable_exits_4_and_writes_nothing(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root 跑測試時 chmod 000 擋不住');
        }
        $a = $this->member(2000105);
        $b = $this->member(2000106);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 6, '鎖檔');
        $path = PushLegacyOutbox::lockPath();
        touch($path);
        $mode = fileperms($path) & 0777;
        chmod($path, 0000);
        try {
            $this->artisan('legacy:push-outbox')->expectsOutputToContain('開不了鎖檔')->assertExitCode(PushLegacyOutbox::EXIT_LOCK_UNAVAILABLE);
        } finally {
            chmod($path, $mode);
        }
        $this->assertSame(4, PushLegacyOutbox::EXIT_LOCK_UNAVAILABLE);
        $this->assertSame(0, DB::connection('legacy')->table('gift')->count(), '舊站沒寫');
        $this->assertNull(DB::table('gifts')->where('id', $g->id)->value('legacy_id'));
        $this->assertSame('pending', $this->outbox()->status);
        $this->push(); // 權限改回來就恢復
        $this->assertSame(1, DB::connection('legacy')->table('gift')->count());
    }

    public function test_own_binding_not_counted_as_taken(): void
    {
        $a = $this->member(2000103);
        $b = $this->member(2000104);
        DB::table('legacy_outbox')->delete();
        $g = $this->send($a, $b, 6, '自己');
        $this->push();
        $lid = (int) DB::table('gifts')->where('id', $g->id)->value('legacy_id');
        $this->assertGreaterThan(0, $lid);
        $got = app(PushLegacyOutbox::class)->matchLegacyGift(DB::connection('legacy'), $this->legacyRowOf($g), $g->id);
        $this->assertSame($lid, $got);
        // 對照：換成別份禮物的編號來核對，同一筆就算已被綁走 → 轉人工
        $this->expectException(\App\Support\LegacyConflict::class);
        app(PushLegacyOutbox::class)->matchLegacyGift(DB::connection('legacy'), $this->legacyRowOf($g), $g->id + 1000);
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
