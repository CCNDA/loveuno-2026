<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 交友條件「只認識有大頭照的人」（熊叔叔 2026-11-30 TG）。預設不勾＝不拘，跟原本一樣
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('pref_has_photo')->default(false)->after('pref_weight_max');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('pref_has_photo');
        });
    }
};
