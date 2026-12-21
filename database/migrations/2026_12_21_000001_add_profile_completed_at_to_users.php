<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 新會員開通（熊叔叔 2026-12-21）：個人資料填完才算開通。已經有的帳號（含舊站匯入）一律當作已開通，不受影響。
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'profile_completed_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->timestamp('profile_completed_at')->nullable()->after('phone_verified_at');
            });
        }
        DB::table('users')->whereNull('profile_completed_at')->update(['profile_completed_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'profile_completed_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropColumn('profile_completed_at');
            });
        }
    }
};
