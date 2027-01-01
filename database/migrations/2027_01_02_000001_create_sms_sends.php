<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 每次寄認證碼留一筆：走哪一家、回什麼代碼、簡訊編號。會員說沒收到時拿編號去查（原本沒有存，查不到）。不存號碼和認證碼
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('country', 3);
            $table->string('provider', 10);
            $table->boolean('ok');
            $table->string('code', 100);
            $table->string('message_id', 100)->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_sends');
    }
};
