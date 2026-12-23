<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 久未登入三段（members:inactive-stages）處理到第幾段、什麼時候處理的。舊站 basic.check_status 的新版版本。
// 0＝還沒處理；1 半年寄過信；2 一年寄過信並藏起來；3 兩年藏起來。之後又登入過就歸零（Asana 1221086075491638）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('inactive_stage')->default(0)->after('legacy_dormant_hidden');
            $table->timestamp('inactive_stage_at')->nullable()->after('inactive_stage');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['inactive_stage', 'inactive_stage_at']);
        });
    }
};
