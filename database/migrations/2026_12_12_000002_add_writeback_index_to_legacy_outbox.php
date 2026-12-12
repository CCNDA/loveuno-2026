<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// legacy_outbox 加「本人回寫」查詢用的索引（Asana 1221231832390321，小布審 S11）
// ImportLegacyExport::isOwnWriteBack 用 model、record_id、status、sent_at 查；原本只有 (status, id)，整表掃描
// 已經有同名索引就跳過；可重跑
return new class extends Migration
{
    private const INDEX = 'legacy_outbox_writeback_idx';

    public function up(): void
    {
        if (! Schema::hasTable('legacy_outbox') || Schema::hasIndex('legacy_outbox', self::INDEX)) {
            return;
        }
        Schema::table('legacy_outbox', function (Blueprint $t) {
            $t->index(['model', 'record_id', 'status', 'sent_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('legacy_outbox') || ! Schema::hasIndex('legacy_outbox', self::INDEX)) {
            return;
        }
        Schema::table('legacy_outbox', function (Blueprint $t) {
            $t->dropIndex(self::INDEX);
        });
    }
};
