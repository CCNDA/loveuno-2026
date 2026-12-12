<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 舊站「交友檔案」沒完成或本人關閉（basic.complete1 < 1）：舊站個人頁、搜尋都只列 complete1 = 1（member/show_profile.php、member/search2021.php），
// 新版搬家沒帶這個狀態，好友清單、認識朋友都列出來了。熊叔叔 2026-12-12 TG 甲「跟舊站一樣：只顯示檔案完成且開著的」。
// 公測期間以舊站為準：每次同步照舊站 complete1 重設（本人在舊站按「開啟檔案」、或把檔案填完，下次同步就出現）。
// 兩年沒登入關閉的（complete1 也是 -1）不算在這裡，照 legacy_dormant_hidden 的規則（本人登入新版就出現，熊叔叔 12/7）。
// 舊站「沒填完」（0）的人在新版把基本資料填完就出現（熊叔叔 2026-12-12 TG 甲；小布審 A1：新版不會寫回舊站，不然公測期間永遠藏著）。
// 本人關閉（-1、-2）的不因為新版填資料而出現。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('legacy_profile_hidden')->default(false)->after('legacy_dormant_hidden');
            $table->smallInteger('legacy_profile_state')->nullable()->after('legacy_profile_hidden'); // 上次同步的舊站 complete1（匯出檔沒有就 null）
            $table->timestamp('legacy_profile_opened_at')->nullable()->after('legacy_profile_state'); // 舊站沒填完、在新版填完基本資料的時間
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['legacy_profile_hidden', 'legacy_profile_state', 'legacy_profile_opened_at']);
        });
    }
};
