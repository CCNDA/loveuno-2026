<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 新版刪掉／退件的「舊站照片」（legacy: 路徑）記下來（小布 11/22 複審第 2 項，Asana 1220767329191271）。
// 公測期間舊站還在用 R2 公開桶的原檔，新版刪照片只刪紀錄、不動原檔；正式切換、舊站下線後再照這張表刪 R2 原檔。
// 不設外鍵：會員註銷後紀錄也要留著，切換那天才知道要刪哪些檔。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_photo_removals', function (Blueprint $table) {
            $table->id();
            $table->string('path', 255);                         // legacy:<目錄>/<檔名>，原樣
            $table->string('source', 40);                        // album／profile_photo_delete／admin_photo_reject／account_delete／backfill:<表>…
            $table->unsignedBigInteger('owner_id')->nullable();  // 照片是誰的
            $table->string('actor', 40)->nullable();             // user:<id>／console／guest
            $table->timestamp('purged_at')->nullable();          // 切換後真的從 R2 刪掉的時間
            $table->timestamp('created_at')->useCurrent();
            $table->index('path');
            $table->index('owner_id');
            $table->index('purged_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_photo_removals');
    }
};
