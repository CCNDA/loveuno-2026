<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D-10 台灣聖經網登入：照舊站 tb_link／tb_nonce（.tools/sql/2026-12-tb_link.sql）。
// u 用 utf8mb4_bin：大小寫、全半形不同就是不同帳號，不能被 unicode_ci 當成同一個。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taiwanbible_links', function (Blueprint $table) {
            $table->string('u', 64)->collation('utf8mb4_bin')->primary();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->dateTime('last_login_at')->nullable();
        });
        Schema::create('taiwanbible_nonces', function (Blueprint $table) {
            $table->char('n', 32)->charset('ascii')->collation('ascii_bin')->primary();
            $table->unsignedInteger('used_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taiwanbible_nonces');
        Schema::dropIfExists('taiwanbible_links');
    }
};
