<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// D-03（Asana 1221669085997774）：管理者隱藏的日記／代禱／留言——別人看不到、作者自己看得到
// 這支只驗資料層（scope、isVisibleTo、留言列表、留言數）；後台按鈕另外一支測
class DiaryHiddenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function member(string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author, string $title, bool $prayer = false): Diary
    {
        $d = $author->diaries()->create([
            'title' => $title, 'body' => '內容', 'visibility' => 'public', 'published_on' => now()->toDateString(),
        ]);
        $d->forceFill(['is_prayer' => $prayer])->save();

        return $d;
    }

    private function comment(Diary $d, User $who, string $body): DiaryComment
    {
        $c = new DiaryComment(['body' => $body]);
        $c->forceFill(['diary_id' => $d->id, 'user_id' => $who->id])->save();

        return $c;
    }

    private function hide($model, User $admin): void
    {
        $model->forceFill(['hidden_at' => now(), 'hidden_by' => $admin->id])->save();
    }

    public function test_hidden_diary_and_prayer_not_visible_to_others(): void
    {
        [$author, $other, $admin] = [$this->member('作者'), $this->member('別人'), $this->member('管理者')];
        $d = $this->diary($author, '被隱藏的日記');
        $p = $this->diary($author, '被隱藏的代禱', true);
        $ok = $this->diary($author, '正常的日記');
        $this->hide($d, $admin);
        $this->hide($p, $admin);

        $ids = Diary::visibleTo($other)->pluck('id')->all();
        $this->assertSame([$ok->id], $ids, '別人只看得到沒被隱藏的');
        $this->assertFalse($d->fresh()->isVisibleTo($other));
        $this->assertFalse($p->fresh()->isVisibleTo($other));
        $this->actingAs($other)->get("/diaries/{$d->id}")->assertNotFound();
        $this->actingAs($other)->get("/diaries/{$p->id}")->assertNotFound();
        $wall = $this->actingAs($other)->get('/')->getContent();
        $this->assertStringNotContainsString('被隱藏的日記', $wall);
        $this->assertStringNotContainsString('被隱藏的代禱', $wall);
        $this->assertStringContainsString('正常的日記', $wall);
    }

    public function test_author_still_sees_own_hidden_diary(): void
    {
        [$author, $admin] = [$this->member('作者'), $this->member('管理者')];
        $d = $this->diary($author, '被隱藏的日記');
        $this->hide($d, $admin);

        $this->assertTrue($d->fresh()->isVisibleTo($author));
        $this->assertContains($d->id, Diary::visibleTo($author)->pluck('id')->all());
        $this->actingAs($author)->get("/diaries/{$d->id}")->assertOk();
    }

    public function test_unhide_restores_visibility(): void
    {
        [$author, $other, $admin] = [$this->member('作者'), $this->member('別人'), $this->member('管理者')];
        $d = $this->diary($author, '先隱藏再恢復');
        $this->hide($d, $admin);
        $d->forceFill(['hidden_at' => null, 'hidden_by' => null])->save();

        $this->assertTrue($d->fresh()->isVisibleTo($other));
        $this->actingAs($other)->get("/diaries/{$d->id}")->assertOk();
    }

    public function test_hidden_comment_only_shown_to_its_writer(): void
    {
        [$author, $writer, $other, $admin] = [$this->member('作者'), $this->member('留言者'), $this->member('別人'), $this->member('管理者')];
        $d = $this->diary($author, '有留言的日記');
        $this->comment($d, $writer, '正常的留言');
        $bad = $this->comment($d, $writer, '被隱藏的留言');
        $this->hide($bad, $admin);

        $page = $this->actingAs($other)->get("/diaries/{$d->id}")->assertOk()->getContent();
        $this->assertStringContainsString('正常的留言', $page);
        $this->assertStringNotContainsString('被隱藏的留言', $page);
        $authorPage = $this->actingAs($author)->get("/diaries/{$d->id}")->getContent();
        $this->assertStringNotContainsString('被隱藏的留言', $authorPage, '日記作者也看不到別人被隱藏的留言');
        $mine = $this->actingAs($writer)->get("/diaries/{$d->id}")->getContent();
        $this->assertStringContainsString('被隱藏的留言', $mine, '留言者自己看得到');

        $this->assertSame(1, Diary::whereKey($d->id)->withInteractions($other)->first()->comments_count, '別人看到的留言數不含被隱藏的');
        $this->assertSame(2, Diary::whereKey($d->id)->withInteractions($writer)->first()->comments_count);
        $this->assertSame(['正常的留言'], DiaryComment::shownTo($other)->pluck('body')->all());
    }

    public function test_hidden_comment_not_on_wall_or_member_page(): void
    {
        [$author, $writer, $other, $admin] = [$this->member('作者'), $this->member('留言者'), $this->member('別人'), $this->member('管理者')];
        $d = $this->diary($author, '牆上的日記');
        $this->hide($this->comment($d, $writer, '被隱藏的留言'), $admin);
        $this->comment($d, $writer, '看得到的留言');

        $wall = $this->actingAs($other)->get('/')->getContent();
        $this->assertStringNotContainsString('被隱藏的留言', $wall);
        $member = $this->actingAs($other)->get("/members/{$author->id}?tab=diary")->getContent();
        $this->assertStringNotContainsString('被隱藏的留言', $member);
    }
}
