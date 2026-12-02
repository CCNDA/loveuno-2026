<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrayerTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name = '會員', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    private function diary(User $author, array $over = []): Diary
    {
        return $author->diaries()->create($over + [
            'title' => '相信神的帶領', 'body' => '受洗後面對一連串的難題', 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
    }

    private function block(User $a, User $b): void
    {
        DB::table('blocks')->insert(['blocker_id' => $a->id, 'blocked_id' => $b->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_mark_diary_as_prayer_request_shows_tag(): void
    {
        $a = $this->member('作者');
        $this->actingAs($a)->post('/diaries', ['title' => '請為我禱告', 'body' => '下週面試', 'visibility' => 'public', 'is_prayer' => '1'])->assertRedirect();
        $d = Diary::firstOrFail();
        $this->assertTrue($d->is_prayer);

        $viewer = $this->member('讀者');
        $this->actingAs($viewer)->get('/')->assertSee('<span class="tag tag-prayer">代禱事項</span>', false);
        $this->actingAs($viewer)->get('/')->assertSee('代禱');

        // 改的時候取消勾選
        $this->actingAs($a)->put("/diaries/{$d->id}", ['title' => '請為我禱告', 'body' => '下週面試', 'visibility' => 'public'])->assertRedirect();
        $this->assertFalse($d->fresh()->is_prayer);
    }

    public function test_pray_toggles_and_counts_once_per_person(): void
    {
        $d = $this->diary($this->member('作者'), ['is_prayer' => true]); // 11/5 起「為你禱告」只在代禱事項
        $v = $this->member('讀者');

        $this->actingAs($v)->post("/diaries/{$d->id}/pray", ['from' => 'wall'])->assertRedirect('/#d' . $d->id)->assertSessionHas('status', '謝謝您為這篇日記禱告。');
        $this->actingAs($v)->get('/')->assertSee('aria-pressed="true"', false)->assertSee('<span data-pray-count>1</span><span class="visually-hidden"> 人禱告</span>', false);

        $this->actingAs($v)->post("/diaries/{$d->id}/pray", ['from' => 'list', 'page' => 2])->assertRedirect('/diaries?mine=1&page=2#d' . $d->id);
        $this->assertSame(0, DB::table('diary_prayers')->count());

        // from 只認三種，其他一律回日記內頁（不能被帶去外站）
        $this->actingAs($v)->post("/diaries/{$d->id}/pray", ['from' => 'https://evil.example/'])->assertRedirect("/diaries/{$d->id}#d{$d->id}");
        $this->assertSame(1, DB::table('diary_prayers')->count());
    }

    // 熊叔叔 11/24 甲「心情日記也加回阿們」：心情日記按鈕是「阿們」；取消要留紀錄，每天搬阿們才不會加回來
    public function test_mood_diary_amen_and_undo_is_recorded(): void
    {
        config(['loveuno.beta_audit' => true]);
        $d = $this->diary($this->member('作者'), ['is_prayer' => false]);
        $v = $this->member('讀者');
        $this->actingAs($v)->get('/')->assertSee('阿們');
        $this->actingAs($v)->post("/diaries/{$d->id}/pray")->assertSessionHas('status', '阿們！謝謝您的回應。');
        $this->assertSame(1, DB::table('diary_prayers')->count());
        $this->actingAs($v)->post("/diaries/{$d->id}/pray")->assertSessionHas('status', '已經取消阿們。');
        $this->assertSame(0, DB::table('diary_prayers')->count());
        $this->assertTrue(DB::table('beta_audits')->where('table_name', 'diary_prayers')->where('action', 'deleted')->where('actor', 'user:' . $v->id)->exists());
    }

    public function test_comment_then_list_and_delete_rules(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $v = $this->member('讀者');
        $other = $this->member('路人');
        \App\Models\Friendship::raise($author, $v, 1); // 11/5 起只有朋友能留言

        $r = $this->actingAs($v)->post("/diaries/{$d->id}/comments", ['body' => "為你禱告\n<b>加油</b>"]);
        $c = DiaryComment::firstOrFail();
        $r->assertRedirect("/diaries/{$d->id}#comment-{$c->id}");
        $this->assertSame($v->id, $c->user_id);

        $html = $this->actingAs($other)->get("/diaries/{$d->id}")->assertOk()->getContent();
        $this->assertStringContainsString('為你禱告<br />', $html);
        $this->assertStringContainsString('&lt;b&gt;加油&lt;/b&gt;', $html); // 有 escape
        $this->assertStringContainsString('留言（1）', $html);
        $this->assertStringNotContainsString('刪掉這則留言', $html); // 路人不能刪

        $this->actingAs($other)->delete("/diaries/{$d->id}/comments/{$c->id}")->assertNotFound();
        $this->actingAs($author)->get("/diaries/{$d->id}")->assertSee('刪掉這則留言');
        $this->actingAs($author)->delete("/diaries/{$d->id}/comments/{$c->id}")->assertRedirect();
        $this->assertSame(0, DiaryComment::count());

        // 驗證：空白、太長
        $this->actingAs($v)->post("/diaries/{$d->id}/comments", ['body' => ''])->assertSessionHasErrors('body');
        $this->actingAs($v)->post("/diaries/{$d->id}/comments", ['body' => str_repeat('字', 501)])->assertSessionHasErrors('body');
    }

    public function test_comment_on_other_diary_url_is_rejected(): void
    {
        $a = $this->member('作者');
        $d1 = $this->diary($a);
        $d2 = $this->diary($a, ['title' => '另一篇']);
        $v = $this->member('讀者');
        $c = new DiaryComment(['body' => 'x']);
        $c->forceFill(['diary_id' => $d1->id, 'user_id' => $v->id])->save();

        $this->actingAs($v)->delete("/diaries/{$d2->id}/comments/{$c->id}")->assertNotFound();
        $this->assertSame(1, DiaryComment::count());
    }

    public function test_private_and_blocked_diaries_cannot_be_prayed_or_commented(): void
    {
        $author = $this->member('作者');
        $private = $this->diary($author, ['visibility' => 'private']);
        $public = $this->diary($author, ['title' => '公開的']);
        $v = $this->member('讀者');

        $this->actingAs($v)->post("/diaries/{$private->id}/pray")->assertNotFound();
        $this->actingAs($v)->post("/diaries/{$private->id}/comments", ['body' => 'hi'])->assertNotFound();

        $this->block($author, $v);
        $this->actingAs($v)->post("/diaries/{$public->id}/pray")->assertNotFound();
        $this->actingAs($v)->post("/diaries/{$public->id}/comments", ['body' => 'hi'])->assertNotFound();
        $this->assertSame(0, DB::table('diary_prayers')->count() + DiaryComment::count());
    }

    public function test_comment_count_matches_what_viewer_can_see(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $bad = $this->member('被封鎖的人');
        $v = $this->member('讀者');
        foreach ([$bad, $author] as $u) {
            $c = new DiaryComment(['body' => '留言']);
            $c->forceFill(['diary_id' => $d->id, 'user_id' => $u->id])->save();
        }
        $this->block($v, $bad);

        $this->actingAs($v)->get('/')->assertSee('1<span class="visually-hidden"> 則</span>', false);
        $this->actingAs($v)->get("/diaries/{$d->id}")->assertSee('留言（1）')->assertSee('1<span class="visually-hidden"> 則</span>', false);
    }

    public function test_comments_from_blocked_people_are_hidden(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $bad = $this->member('被封鎖的人');
        $v = $this->member('讀者');
        $c = new DiaryComment(['body' => '不想看到的留言']);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $bad->id])->save();

        $this->actingAs($v)->get("/diaries/{$d->id}")->assertSee('不想看到的留言');
        $this->block($v, $bad);
        $this->actingAs($v)->get("/diaries/{$d->id}")->assertDontSee('不想看到的留言');
    }

    public function test_diary_image_is_public_right_away(): void
    {
        // 熊叔叔 10/29「1B」：日記照片不用審核
        Storage::fake('avatars');
        $a = $this->member('作者');
        $v = $this->member('讀者');

        $this->actingAs($a)->post('/diaries', [
            'title' => '有照片', 'body' => '內容', 'visibility' => 'public',
            'image' => UploadedFile::fake()->image('p.png', 2400, 1200),
        ])->assertRedirect()->assertSessionHas('status', '日記發表了。');
        $d = Diary::firstOrFail();
        [$w, $h] = getimagesizefromstring(Storage::disk('avatars')->get($d->image_path));
        $this->assertSame([1200, 600], [$w, $h]); // 只縮不裁

        $this->actingAs($v)->get("/diaries/{$d->id}/image")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($v)->get('/')->assertSee("/diaries/{$d->id}/image", false);
        $this->actingAs($v)->get('/admin/photos')->assertForbidden();

        // 不公開的日記：別人看不到照片
        $d->update(['visibility' => 'private']);
        $this->actingAs($v)->get("/diaries/{$d->id}/image")->assertNotFound();
        $d->update(['visibility' => 'public']);

        // 拿掉照片：檔案刪掉
        $path = $d->fresh()->image_path;
        $this->actingAs($a)->put("/diaries/{$d->id}", ['title' => '有照片', 'body' => '內容', 'visibility' => 'public', 'remove_image' => '1'])->assertRedirect();
        Storage::disk('avatars')->assertMissing($path);
        $this->assertNull($d->fresh()->image_path);
    }

    public function test_comment_from_wall_card(): void
    {
        // 熊叔叔 10/29「2照設計」：留言框在心情日記牆卡片上
        $author = $this->member('作者');
        $d = $this->diary($author);
        $v = $this->member('讀者');
        \App\Models\Friendship::raise($author, $v, 1); // 11/5 起只有朋友能留言

        $this->actingAs($v)->get('/')->assertSee('id="comment-body-' . $d->id . '"', false)->assertSee('placeholder="請輸入留言"', false);
        $this->actingAs($v)->post("/diaries/{$d->id}/comments", ['body' => '為你禱告', 'from' => 'wall'])->assertRedirect('/#d' . $d->id);
        $this->actingAs($v)->get('/')->assertSee('為你禱告')->assertSee('剛剛');

        // 錯誤只出現在那一張卡片
        $other = $this->diary($author, ['title' => '另一篇']);
        $this->actingAs($v)->post("/diaries/{$other->id}/comments", ['body' => '', 'from' => 'wall'])
            ->assertRedirect('/#d' . $other->id)->assertSessionHasErrorsIn('comment' . $other->id, 'body');
    }

    public function test_wall_card_shows_latest_two_comments_and_more(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $v = $this->member('讀者');
        foreach (['第一則', '第二則', '第三則', '第四則'] as $i => $text) {
            $c = new DiaryComment(['body' => $text]);
            $c->forceFill(['diary_id' => $d->id, 'user_id' => $v->id, 'created_at' => now()->subMinutes(10 - $i)])->save();
        }

        // 熊叔叔 12/2：留言預設收起來，「留言 N」那顆就是開關（11/6 是先顯示最新 2 則＋「更多」）
        $html = $this->actingAs($v)->get('/')->getContent();
        $this->assertStringContainsString('data-comments-toggle aria-controls="wall-comments-list-' . $d->id . '"', $html);
        $this->assertStringContainsString('第四則', $html);
        $this->assertStringNotContainsString('看全部', $html);
    }

    public function test_wall_comment_error_shows_on_that_card(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author);
        $this->actingAs($author)->post("/diaries/{$d->id}/comments", ['body' => '', 'from' => 'wall']);
        $this->actingAs($author)->get('/')->assertSee('id="comment-error-' . $d->id . '"', false)->assertSee('請填寫留言。');
    }

    public function test_deleting_diary_removes_image_prayers_and_comments(): void
    {
        Storage::fake('avatars');
        $a = $this->member('作者');
        $this->actingAs($a)->post('/diaries', ['title' => 't', 'body' => 'b', 'visibility' => 'public', 'image' => UploadedFile::fake()->image('p.jpg', 800, 800)]);
        $d = Diary::firstOrFail();
        $v = $this->member('讀者');
        $this->actingAs($v)->post("/diaries/{$d->id}/pray");
        $this->actingAs($v)->post("/diaries/{$d->id}/comments", ['body' => 'hi']);

        $path = $d->image_path;
        $this->actingAs($a)->delete("/diaries/{$d->id}")->assertRedirect('/diaries?mine=1');
        Storage::disk('avatars')->assertMissing($path);
        $this->assertSame(0, DB::table('diary_prayers')->count() + DiaryComment::count());
    }

    public function test_bad_image_rejected_without_saving_diary(): void
    {
        Storage::fake('avatars');
        $a = $this->member('作者');
        $this->actingAs($a)->post('/diaries', ['title' => 't', 'body' => 'b', 'visibility' => 'public', 'image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('image');
        $this->assertSame(0, Diary::count());
    }

    public function test_relative_time_in_chinese(): void
    {
        $c = new DiaryComment;
        foreach ([[30, '剛剛'], [600, '10分鐘前'], [3600 * 20, '20小時前'], [86400, '1天前']] as [$sec, $want]) {
            $c->created_at = now()->subSeconds($sec);
            $this->assertSame($want, $c->ago());
        }
    }
}
