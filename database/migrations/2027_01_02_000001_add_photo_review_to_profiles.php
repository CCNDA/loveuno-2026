<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 還沒審的大頭照另外放（熊叔叔 2027-01-02 TG「頭像未通過不應該顯示，不通過的時候保留原狀，舊頭像或是文字」；Asana 1221943386036031）。
// photo_path／photo_status＝現在站上顯示的那張（只會是 approved 或空）；photo_review_*＝送審的那張：
// photo_review_status 空＝沒有送審、pending＝等審核、rejected＝沒通過（photo_review_reason 是原因，檔案已刪）。
return new class extends Migration
{
    public function up(): void
    {
        // 送審的照片只有本人和管理員看得到。原檔還在舊站公開空間的不能算（知道網址就打得開），有的話先停下，由人處理。
        // 2027-01-02 正式站只讀查過：等審核的 0 張
        $public = DB::table('profiles')->where('photo_status', 'pending')->where(fn ($q) => $q->where('photo_path', 'like', 'legacy:%')->orWhere('photo_path', 'like', 'lg-%'))->orderBy('user_id')->pluck('user_id');
        if ($public->isNotEmpty()) {
            throw new RuntimeException('有 ' . $public->count() . ' 張等審核的照片，原檔在舊站公開空間（會員編號 ' . $public->implode('、') . '），先處理再跑。');
        }
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('photo_review_path')->nullable()->after('photo_updated_at');
            $table->string('photo_review_status', 16)->default('')->after('photo_review_path')->index();
            $table->string('photo_review_reason', 40)->default('')->after('photo_review_status');
            $table->timestamp('photo_review_at')->nullable()->after('photo_review_reason');
        });
        // updated_at 不動
        DB::table('profiles')->where('photo_status', 'pending')->update([
            'photo_review_path' => DB::raw('photo_path'), 'photo_review_status' => 'pending', 'photo_review_at' => DB::raw('photo_updated_at'),
            'photo_path' => null, 'photo_status' => '', 'updated_at' => DB::raw('updated_at'),
        ]);
        DB::table('profiles')->where('photo_status', 'rejected')->update([
            'photo_review_status' => 'rejected', 'photo_review_at' => DB::raw('photo_updated_at'), 'photo_status' => '', 'updated_at' => DB::raw('updated_at'),
        ]);
    }

    // 退版：原本沒有照片的，送審那張放回去；已經有通過的照片的，保留通過的那張。
    // 後面這種送審的檔案會留在磁碟上沒人用：退版前先查 SELECT user_id, photo_review_path FROM profiles WHERE photo_review_status='pending' AND photo_path IS NOT NULL;
    public function down(): void
    {
        DB::table('profiles')->where('photo_review_status', 'pending')->whereNull('photo_path')->update([
            'photo_path' => DB::raw('photo_review_path'), 'photo_status' => 'pending', 'photo_updated_at' => DB::raw('photo_review_at'), 'updated_at' => DB::raw('updated_at'),
        ]);
        DB::table('profiles')->where('photo_review_status', 'rejected')->whereNull('photo_path')->update([
            'photo_status' => 'rejected', 'photo_updated_at' => DB::raw('photo_review_at'), 'updated_at' => DB::raw('updated_at'),
        ]);
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropIndex(['photo_review_status']);
            $table->dropColumn(['photo_review_path', 'photo_review_status', 'photo_review_reason', 'photo_review_at']);
        });
    }
};
