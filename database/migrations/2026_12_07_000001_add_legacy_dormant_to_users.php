<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 舊站「兩年沒登入關閉」跟「管理員封鎖」都可能是 basic.status = -1，光看 legacy_status 分不出來：
// - 兩年沒登入關閉：舊站排程 check_mail_queue.php 寫 status = -1、complete1 = -1（只從 status 2 關）
// - 管理員封鎖：status = status * -1（1～6 → -1～-6），complete1 不動
// legacy_dormant 記「上次同步時舊站是兩年沒登入關閉」，這種人匯入後不當停權（熊叔叔 2026-12-07 TG 甲：久未登入不是停權，重新登入就恢復）。
// 只是舊站的事實，不是新版的新狀態；新版自己的「久未登入關閉」狀態另外做。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('legacy_dormant')->default(false)->after('legacy_status');
            // 久未登入關閉、還沒回來登入：別人看不到（列表、推薦、個人頁…，跟舊站 complete1=-1 一樣）。本人在新版登入成功就清掉。
            // 跟 legacy_dormant 分開：那個記舊站的事實（同步、能不能在新版解除停權靠它），這個是新版要不要藏
            $table->boolean('legacy_dormant_hidden')->default(false)->after('legacy_dormant');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['legacy_dormant', 'legacy_dormant_hidden']);
        });
    }
};
