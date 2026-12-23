<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D-03（Asana 1221669085997774，熊叔叔 12/12 TG「甲 上線前做好」）：管理者隱藏日記／代禱／留言。
// 代禱就是 is_prayer=1 的日記，同一張表。隱藏＝別人看不到、作者自己看得到（有標示）；恢復＝清掉這兩欄。
// hidden_by 不設外鍵：管理者帳號註銷後紀錄照留（誰做的另記在 admin_actions）。
return new class extends Migration
{
    public function up(): void
    {
        foreach (['diaries', 'diary_comments'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->timestamp('hidden_at')->nullable();
                $table->unsignedBigInteger('hidden_by')->nullable();
                $table->index('hidden_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['diaries', 'diary_comments'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropIndex(['hidden_at']);
                $table->dropColumn(['hidden_at', 'hidden_by']);
            });
        }
    }
};
