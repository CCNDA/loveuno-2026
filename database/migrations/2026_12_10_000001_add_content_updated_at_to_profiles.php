<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 個人頁「最近更新」用的時間（熊叔叔 2026-12-10 TG「最近更新/最近登入 感覺時間點怪怪的」→ 甲 照這樣修；Asana 1221374392480982）。
// 原本拿 profiles.updated_at：舊站搬過來的 19,476 人全是 11/23 匯入那天，同步一跑又會刷成今天。
// 改成：會員在新版網站上改資料時寫入（Profile 的 saving），舊站 basic.modify_date 比較新就用舊站的（legacy:sync-activity）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->timestamp('content_updated_at')->nullable()->after('cover_updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('content_updated_at');
        });
    }
};
