<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// legacy_outbox 回寫查詢索引（Asana 1221231832390321，小布審 S11）
class LegacyOutboxWriteBackIndexTest extends TestCase
{
    use RefreshDatabase;

    // 這支測試會做 DDL（MariaDB 會隱含 commit），不包交易；結束時索引一定建回去，資料庫狀態不變
    protected $connectionsToTransact = [];

    private const INDEX = 'legacy_outbox_writeback_idx';

    private function migration(): object
    {
        return require database_path('migrations/2026_12_12_000002_add_writeback_index_to_legacy_outbox.php');
    }

    private function indexColumns(): ?array
    {
        foreach (Schema::getIndexes('legacy_outbox') as $i) {
            if ($i['name'] === self::INDEX) {
                return $i['columns'];
            }
        }

        return null;
    }

    public function test_migration_creates_index_and_down_removes_it(): void
    {
        $m = $this->migration();
        try {
            // migrate 跑過：索引在、欄位順序對
            $this->assertSame(['model', 'record_id', 'status', 'sent_at'], $this->indexColumns());

            $m->down();
            $this->assertNull($this->indexColumns(), 'down() 要拿掉索引');
            $m->down(); // 沒有索引時 down() 不報錯
            $this->assertTrue(Schema::hasIndex('legacy_outbox', ['status', 'id']), '原本的 (status, id) 索引不能被拿掉');

            $m->up();
            $this->assertSame(['model', 'record_id', 'status', 'sent_at'], $this->indexColumns());
            $m->up(); // 已經有就跳過，不報錯
            $this->assertSame(['model', 'record_id', 'status', 'sent_at'], $this->indexColumns());
        } finally {
            if ($this->indexColumns() === null) {
                $m->up();
            }
        }
    }

    public function test_writeback_query_can_use_index(): void
    {
        $rows = DB::select("EXPLAIN SELECT 1 FROM legacy_outbox WHERE model = 'User' AND record_id = '123' AND status = 'sent'"
            ." AND sent_at BETWEEN '2026-12-01 00:00:00' AND '2026-12-01 00:10:00' LIMIT 1");
        $keys = implode(',', array_map(fn ($r) => (string) ($r->possible_keys ?? ''), $rows));
        $this->assertStringContainsString(self::INDEX, $keys);
    }

    // 只對舊站 -1／-1 的人做回寫判斷：其他狀態不查 legacy_outbox，判斷結果不變
    public function test_member_kind_only_checks_writeback_for_minus_one_minus_one(): void
    {
        $m = [
            'dormant_queued_at' => '2026-11-01 00:00:00', 'dormant_mailed_at' => '2026-11-08 00:00:00',
            'modify_date' => '2026-11-05 00:00:00', 'login_date' => '2024-01-01 00:00:00',
        ];

        $this->assertSame(['active', 0], $this->kindAndOutboxQueries($m + ['status' => 2, 'complete1' => 1]));
        $this->assertSame(['suspended', 0], $this->kindAndOutboxQueries($m + ['status' => -2, 'complete1' => -1]));
        $this->assertSame(['suspended', 0], $this->kindAndOutboxQueries($m + ['status' => -1, 'complete1' => 1]));
        $this->assertSame(['unverified', 0], $this->kindAndOutboxQueries($m + ['status' => 1, 'complete1' => -1]));

        // -1／-1 照舊查回寫（排進佇列後、關閉前被動過、本人沒再登入 → 當管理員動的 → 停權）
        [$k, $n] = $this->kindAndOutboxQueries($m + ['status' => -1, 'complete1' => -1]);
        $this->assertSame('suspended', $k);
        $this->assertGreaterThan(0, $n);
    }

    private function kindAndOutboxQueries(array $row): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $k = (new \ReflectionMethod(\App\Console\Commands\ImportLegacyExport::class, 'memberKind'))->invoke(null, $row, 999);
        $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'legacy_outbox')));
        DB::disableQueryLog();

        return [$k, $n];
    }
}
