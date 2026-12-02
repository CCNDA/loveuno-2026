<?php

use App\Models\Note;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 紙條改成討論串（熊叔叔 2026-12-02「新議題和回覆是要切開不是像現在綁一起」）：
// thread_id 指向主題那一張；主題自己指向自己。只加欄位、回填，原本的資料不動；可重跑（只填還是空的）。
// 舊站搬來的（熊叔叔 12/2「舊的可以歸，一則留言只會有一則回應」）：留言 guestbook 是主題，同一個 legacy_id 的 guestbook_reply 是它的回覆。
// 新站自己寫的：兩人之間照時間排，沒標題或「Re:」開頭的接在前一個主題，其他的各自一個主題。
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notes', 'thread_id')) {
            Schema::table('notes', function (Blueprint $t) {
                $t->unsignedBigInteger('thread_id')->nullable()->after('recipient_id');
                $t->index('thread_id');
            });
        }
        Note::assignLegacyThreads();

        $last = []; // "小id-大id" => 這兩人目前最新的主題
        foreach (DB::table('notes')->whereNull('thread_id')->whereNull('legacy_source')->orderBy('id')->get(['id', 'sender_id', 'recipient_id', 'title']) as $n) {
            $pair = min($n->sender_id, $n->recipient_id) . '-' . max($n->sender_id, $n->recipient_id);
            if (! array_key_exists($pair, $last)) {
                $last[$pair] = DB::table('notes')->whereNotNull('thread_id')->where('id', '<', $n->id)
                    ->where(fn ($w) => $w->where(fn ($a) => $a->where('sender_id', $n->sender_id)->where('recipient_id', $n->recipient_id))
                        ->orWhere(fn ($b) => $b->where('sender_id', $n->recipient_id)->where('recipient_id', $n->sender_id)))
                    ->orderByDesc('id')->value('thread_id');
            }
            $title = trim((string) $n->title);
            $isReply = $last[$pair] && ($title === '' || preg_match('/^Re[:：]/iu', $title));
            $thread = $isReply ? $last[$pair] : $n->id;
            DB::table('notes')->where('id', $n->id)->update(['thread_id' => $thread]);
            $last[$pair] = $thread;
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notes', 'thread_id')) {
            Schema::table('notes', function (Blueprint $t) {
                $t->dropIndex(['thread_id']);
                $t->dropColumn('thread_id');
            });
        }
    }
};
