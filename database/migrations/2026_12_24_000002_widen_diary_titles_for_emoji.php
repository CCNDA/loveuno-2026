<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 日記標題也能放愛諾園表情（熊叔叔 2026-12-24 TG「lutt5 1/1 前就要」；Asana 1221820255490520）。
// 標題存代碼 [lu:char-see_you_sunday]（最長 24 字元），畫面上一個表情算 1 字、上限仍是 150 字（App\Rules\LuMax）；
// 欄位放寬到 4000 字元（App\Models\Diary::TITLE_MAX_CHARS），150 字全放表情也裝得下。只放寬、不改既有資料。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('diaries', function (Blueprint $table) {
            $table->string('title', 4000)->change();
        });
        Schema::table('diary_drafts', function (Blueprint $table) {
            $table->string('title', 4000)->default('')->change();
        });
    }

    // 退回 150：放了表情、超過 150 字元的標題在嚴格模式下會讓這步失敗（不會偷偷截斷）。
    // 退版前先查 SELECT id FROM diaries WHERE CHAR_LENGTH(title) > 150; 有的話先處理。
    public function down(): void
    {
        Schema::table('diaries', function (Blueprint $table) {
            $table->string('title', 150)->change();
        });
        Schema::table('diary_drafts', function (Blueprint $table) {
            $table->string('title', 150)->default('')->change();
        });
    }
};
