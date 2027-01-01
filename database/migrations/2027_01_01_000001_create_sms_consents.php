<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 美國、加拿大（+1）手機收簡訊的同意紀錄：誰、哪支號碼、看到哪一版文字、從哪一頁、什麼時候同意。
// 每次按「寄認證碼」都要重新勾，所以一次一筆。註銷帳號時跟其他個資一起刪（AccountDeleter）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_consents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('phone', 32);
            $t->string('text_version', 20);
            $t->string('source', 40);
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_consents');
    }
};
