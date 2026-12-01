<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 停權分兩種（熊叔叔 2026-12-01 TG）：hold＝停用（帳號有問題，請與我們聯繫）、ban＝停權（違規）。
// 原本已經停權的帳號這一欄是 null，當成 ban（文字跟行為都跟原本一樣）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('suspend_kind', 10)->nullable()->after('suspended_reason');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('suspend_kind');
        });
    }
};
