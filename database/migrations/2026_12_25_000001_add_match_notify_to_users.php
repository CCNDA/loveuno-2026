<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 新朋友配對通知（熊叔叔 2026-12-25 TG；Asana 1221833815464088）：
// notify_match＝交友條件頁「新朋友配對通知」開關，預設開；match_notified_at＝上次寄配對通知信的時間（下次只算這之後開通的新朋友）。
// 放最後、有預設值／可空：MariaDB 立即加欄，不重建表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'notify_match')) {
                $t->boolean('notify_match')->default(true);
            }
            if (! Schema::hasColumn('users', 'match_notified_at')) {
                $t->timestamp('match_notified_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            foreach (['notify_match', 'match_notified_at'] as $c) {
                if (Schema::hasColumn('users', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
