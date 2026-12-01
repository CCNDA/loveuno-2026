<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 寫日記／代禱的草稿（熊叔叔 2026-12-01：「還沒發送前可以是草稿」「但都是維持當天」→ 存主機、每人每種一份、只留當天）。
// 跟 diaries 分開一張表：草稿永遠不會出現在日記牆、個人頁、搜尋、同步裡。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);                 // diary（心情日記）｜prayer（需要代禱）
            $table->string('title', 150)->default('');
            $table->text('body')->nullable();
            $table->string('visibility', 10)->default('public');
            $table->string('form_token', 40)->default(''); // 哪一次打開表單存的：同一張表單改了類型，舊類型那份跟著清掉
            $table->timestamps();
            $table->unique(['user_id', 'kind']);
            $table->index('updated_at');                // 每天清掉昨天以前的
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_drafts');
    }
};
