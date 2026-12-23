<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 管理員對會員的內部備註（熊叔叔 12/19 TG「給管理員針對會員有一個內部的備註」；選「甲 一則一則累加（記誰、何時寫，舊的不能改）」；只做新站）
// Asana 1221672018784145。只新增：沒有 updated_at、程式裡沒有修改／刪除的路徑。
// 不設外鍵：會員註銷後備註也要留著（同一個人換帳號回來時查得到以前的事）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_member_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');               // 備註的是哪位會員
            $table->unsignedBigInteger('admin_id')->nullable();  // 誰寫的
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_member_notes');
    }
};
