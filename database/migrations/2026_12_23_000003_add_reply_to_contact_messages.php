<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D-07 後台回信給會員（熊叔叔 2026-12-12 TG 按「甲 上線前做寄信給會員」；Asana 1221669052500519）：
// 記下回了什麼、誰、什麼時候（信從愛諾園寄出，不露管理員自己的信箱）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->text('reply_body')->nullable()->after('handled_at');
            $table->foreignId('replied_by')->nullable()->after('reply_body')->constrained('users')->nullOnDelete();
            $table->timestamp('replied_at')->nullable()->after('replied_by');
        });
    }

    public function down(): void
    {
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replied_by');
            $table->dropColumn(['reply_body', 'replied_at']);
        });
    }
};
