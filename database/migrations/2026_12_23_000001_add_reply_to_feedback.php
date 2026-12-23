<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 後台回覆回報（熊叔叔 2026-12-16 TG；12/23 三題都選甲）：記下回了什麼、用紙條還是 Email、誰、什麼時候
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feedback', function (Blueprint $table) {
            $table->text('reply_body')->nullable()->after('handled_at');
            $table->string('replied_via', 10)->nullable()->after('reply_body'); // note／email
            $table->foreignId('replied_by')->nullable()->after('replied_via')->constrained('users')->nullOnDelete();
            $table->timestamp('replied_at')->nullable()->after('replied_by');
        });
    }

    public function down(): void
    {
        Schema::table('feedback', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replied_by');
            $table->dropColumn(['reply_body', 'replied_via', 'replied_at']);
        });
    }
};
