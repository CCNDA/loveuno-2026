<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 會員自己換密碼的時間（會員中心改密碼、忘記密碼重設）。登入時框架重算雜湊不算。
// 切換前對帳（legacy:reconcile-credentials）有這欄就不必從 beta_audits 推論（小布 12/24 審查；Asana 1221265817500786）。
// 放最後一欄、可空：MariaDB 立即加欄，不重建表。舊資料留空（不知道）。
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'password_changed_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->timestamp('password_changed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'password_changed_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropColumn('password_changed_at');
            });
        }
    }
};
