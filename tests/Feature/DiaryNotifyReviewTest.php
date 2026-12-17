<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryAmenNotice;
use App\Models\Profile;
use App\Models\User;
use App\Support\DiaryNotify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 小布 12/12 審 feat/diary-notify-author 的三個提醒（Asana 1221435078035833）
class DiaryNotifyReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function member(string $name, array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author): Diary
    {
        return $author->diaries()->create([
            'title' => '感恩的一天', 'body' => '內容', 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
    }

    private function bell(User $me): string
    {
        return $this->actingAs($me)->get('/')->getContent();
    }

    // 提醒 1：併通知的判斷前先鎖住日記那一列，兩個同時按的人才會排隊（不會都以為沒有 open 那筆）
    public function test_amen_locks_diary_row_before_merge_check(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        DB::enableQueryLog();
        DiaryNotify::amen($d, $this->member('讀者甲'));
        $sqls = array_map(fn ($q) => strtolower($q['query']), DB::getQueryLog());
        $lockAt = null;
        $checkAt = null;
        foreach ($sqls as $i => $sql) {
            if ($lockAt === null && str_contains($sql, 'from `diaries`') && str_contains($sql, 'for update')) {
                $lockAt = $i;
            }
            if ($checkAt === null && str_contains($sql, 'from `diary_amen_notices`')) {
                $checkAt = $i;
            }
        }
        $this->assertNotNull($lockAt, '沒有鎖日記那一列');
        $this->assertNotNull($checkAt);
        $this->assertLessThan($checkAt, $lockAt, '鎖要在查 diary_amen_notices 之前');
    }

    // 提醒 2：按阿們的人後來被暫停（別人看不到），作者的通知鈴不再列他
    public function test_bell_hides_amen_from_hidden_actor(): void
    {
        $author = $this->member('作者');
        $v = $this->member('讀者甲');
        $d = $this->diary($author);
        DiaryNotify::amen($d, $v);
        $this->assertStringContainsString('讀者甲 為你的日記', $this->bell($author));

        $v->forceFill(['is_active' => false])->save();
        $this->assertStringNotContainsString('讀者甲 為你的日記', $this->bell($author));
    }

    public function test_bell_hides_comment_from_hidden_actor(): void
    {
        $author = $this->member('作者');
        $v = $this->member('留言的人');
        $d = $this->diary($author);
        $c = new \App\Models\DiaryComment(['body' => '加油']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $v->id])->save();
        $this->assertStringContainsString('留言的人 回應了你的日記', $this->bell($author));

        $v->forceFill(['legacy_dormant_hidden' => true])->save();
        $this->assertStringNotContainsString('留言的人 回應了你的日記', $this->bell($author));
    }

    // 提醒 3：超過保留天數的阿們通知每天清掉，還在保留期的留著
    public function test_prune_amen_notices_keeps_recent(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $old = DiaryAmenNotice::create(['diary_id' => $d->id, 'user_id' => $author->id, 'actor_ids' => [1]]);
        $old->forceFill(['created_at' => now()->subDays(DiaryNotify::AMEN_KEEP_DAYS + 1), 'updated_at' => now()->subDays(DiaryNotify::AMEN_KEEP_DAYS + 1)])->saveQuietly();
        $new = DiaryAmenNotice::create(['diary_id' => $d->id, 'user_id' => $author->id, 'actor_ids' => [2]]);

        Artisan::call('diaries:prune-amen-notices');

        $this->assertDatabaseMissing('diary_amen_notices', ['id' => $old->id]);
        $this->assertDatabaseHas('diary_amen_notices', ['id' => $new->id]);
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'diaries:prune-amen-notices'));
        $this->assertCount(1, $events);
    }
}
