<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 手機認證填的號碼已經用在別的帳號、被擋下來：只記最近一次的時間和國碼（不記號碼，也不記是哪個帳號），後台會員頁看得到
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('phone_taken_at')->nullable();
            $table->string('phone_taken_country', 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone_taken_at', 'phone_taken_country']);
        });
    }
};
