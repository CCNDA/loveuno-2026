<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 管理員在後台手動通過手機認證的時間（熊叔叔 2026-12-02「要多做一個給管理員用的手動認證」）。
// 有值＝這位會員的手機認證是新版後台手動給的：舊站同步不會把它洗掉（舊站那邊沒有這位的認證紀錄）。
// 認證到期（12 個月）或會員自己重新用簡訊認證時清空。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('phone_manual_at')->nullable()->after('phone_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone_manual_at');
        });
    }
};
