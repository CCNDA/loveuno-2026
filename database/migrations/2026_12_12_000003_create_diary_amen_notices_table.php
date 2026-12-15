<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 日記被按阿們／為你禱告時給作者的通知（熊叔叔 2026-12-01「有人按阿門，沒有通知」，Asana 1221054475708807）。
// 不直接從 diary_prayers 算：每天從舊站搬來的阿們 created_at 是搬的時間，算進去會一次跳出一大堆「剛剛」。
// 只有在新站按的（DiaryInteractionController）才寫一筆；同一篇 30 分鐘內好幾個人按，併成同一筆（actor_ids 加人）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_amen_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('diary_id')->constrained('diaries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete(); // 日記作者（收通知的人）
            $table->json('actor_ids');                                              // 按的人，照按的順序，最後一個是最新的
            $table->timestamps();                                                   // created_at＝這一筆開始的時間（併入的窗口從這裡算）；updated_at＝最後一個人按的時間
            $table->index(['diary_id', 'created_at']);
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_amen_notices');
    }
};
