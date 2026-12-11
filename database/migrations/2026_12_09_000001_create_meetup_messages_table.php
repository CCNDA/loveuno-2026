<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 約會留言板：照舊站 member/show_private_date.php「關於本約會的留言」（資料表 private_date_guestbook）。
// 熊叔叔 2026-12-09「約會也要有留言板」，Asana 1221307820507553。
// 約會刪掉（註銷帳號會刪約會）留言跟著刪，跟舊站 delete_profile_final.php 一樣。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetup_messages', function (Blueprint $table) {
            $table->id();
            $table->string('legacy_source', 24)->nullable();    // 舊站搬來的：private_date_guestbook（22 字）
            $table->unsignedInteger('legacy_id')->nullable();
            $table->foreignId('meetup_id')->constrained('meetups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['meetup_id', 'id']);
            $table->unique(['legacy_source', 'legacy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meetup_messages');
    }
};
