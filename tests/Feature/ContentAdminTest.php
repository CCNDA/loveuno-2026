<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// D-03（Asana 1221669085997774）第二步：後台「內容管理」隱藏／恢復／刪除日記、代禱、留言
class ContentAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function member(string $name, bool $admin = false): User
    {
        $u = User::factory()->create(['name' => $name]);
        if ($admin) {
            $u->forceFill(['is_admin' => true])->save();
        }
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function diary(User $author, string $title, bool $prayer = false): Diary
    {
        $d = $author->diaries()->create([
            'title' => $title, 'body' => '內容' . $title, 'visibility' => 'public', 'published_on' => now()->toDateString(),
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

    public function test_only_admin_can_use_content_admin(): void
    {
        $author = $this->member('作者');
        $d = $this->diary($author, '日記一');
        $this->actingAs($author)->get(route('admin.content'))->assertForbidden();
        $this->actingAs($author)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => 'x'])->assertForbidden();
        $this->assertNull($d->fresh()->hidden_at);
        $c = $this->comment($d, $author, '自己的留言');
        $this->actingAs($author)->post(route('admin.content.comment', [$c, 'hide']), ['reason' => 'x'])->assertForbidden();
        $this->assertNull($c->fresh()->hidden_at);
    }

    // 小雙 12/23 PR #37 審查 1：通知鈴不列被隱藏的留言（日記作者也看不到別人被隱藏的留言）
    public function test_notification_bell_skips_hidden_comment(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $other = $this->member('留言的人');
        $d = $this->diary($author, '心情一');
        $c = $this->comment($d, $other, '一則留言');
        $kinds = fn () => array_column(\App\Support\Notifications::for($author->fresh()), 'kind');
        $this->assertContains('comment', $kinds());
        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'hide']), ['reason' => '騷擾或人身攻擊'])->assertRedirect();
        $this->assertNotContains('comment', $kinds());
        $this->assertStringNotContainsString('回應了你的日記', $this->actingAs($author)->get('/')->assertOk()->getContent());
        // 恢復後又列出來
        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'unhide']), ['reason' => '誤判'])->assertRedirect();
        $this->assertContains('comment', $kinds());
    }

    // 小雙 12/23 審查 2：「我的心情日記」列表也要有隱藏標示
    public function test_my_diary_list_marks_hidden(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $d = $this->diary($author, '被隱藏的');
        $this->diary($author, '正常的');
        $this->assertStringNotContainsString('管理員已隱藏', $this->actingAs($author)->get('/diaries?mine=1')->assertOk()->getContent());
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => '不雅內容'])->assertRedirect();
        $html = $this->actingAs($author)->get('/diaries?mine=1')->assertOk()->getContent();
        $item = substr($html, strpos($html, 'id="d' . $d->id . '"'));
        $item = substr($item, 0, strpos($item, '</article>'));
        $this->assertStringContainsString('管理員已隱藏，別人看不到', $item);
        $this->assertSame(1, substr_count($html, '管理員已隱藏'), '沒被隱藏的那篇不標');
    }

    // 小雙 12/23 審查 3：會員管理頁的管理紀錄要看得到內容處置的種類、摘要、原因（照樣跳脫）
    public function test_member_admin_page_shows_content_action_detail(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $other = $this->member('留言的人');
        $d = $this->diary($author, '<b>標題</b>');
        $c = $this->comment($d, $other, '一則留言');
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => '廣告或詐騙'])->assertRedirect();
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'unhide']), ['reason' => '誤判'])->assertRedirect();
        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'delete']), ['reason' => '騷擾', 'confirm' => '1'])->assertRedirect();

        $page = $this->actingAs($admin)->get(route('admin.members.show', $author))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#隱藏內容\s*：日記〈&lt;b&gt;標題&lt;/b&gt;〉（廣告或詐騙）#u', $page);
        $this->assertMatchesRegularExpression('#恢復內容\s*：日記〈&lt;b&gt;標題&lt;/b&gt;〉（誤判）#u', $page);
        $this->assertStringNotContainsString('<b>標題</b>', $page);
        $page2 = $this->actingAs($admin)->get(route('admin.members.show', $other))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#刪除內容\s*：留言〈一則留言〉（騷擾）#u', $page2);
    }

    // 小雙 12/23 審查建議：刪日記時附圖等交易成功才刪
    public function test_delete_diary_removes_photo_after_commit(): void
    {
        \Illuminate\Support\Facades\Storage::fake('avatars');
        \Illuminate\Support\Facades\Storage::disk('avatars')->put('diary/x.jpg', 'img');
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $d = $this->diary($author, '有圖的');
        $d->forceFill(['image_path' => 'diary/x.jpg'])->save();
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'delete']), ['reason' => '廣告', 'confirm' => '1'])->assertRedirect();
        $this->assertNull(Diary::find($d->id));
        \Illuminate\Support\Facades\Storage::disk('avatars')->assertMissing('diary/x.jpg');
    }

    public function test_hide_and_unhide_diary_prayer_and_comment_with_log(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $other = $this->member('別人');
        $d = $this->diary($author, '心情一');
        $p = $this->diary($author, '代禱一', true);
        $c = $this->comment($d, $other, '一則留言');

        $page = $this->actingAs($admin)->get(route('admin.content'))->assertOk()->getContent();
        $this->assertStringContainsString('心情一', $page);
        $this->assertStringContainsString('代禱一', $page);
        $this->assertStringContainsString('一則留言', $page);

        $r = $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => '廣告或詐騙'])->assertRedirect();
        $this->assertStringEndsWith('#d' . $d->id, $r->headers->get('Location'));
        // 訊息放在這一筆裡（頁面會跳到這一筆，頁首的訊息看不到）
        $html = $this->actingAs($admin)->followingRedirects()->post(route('admin.content.diary', [$p, 'hide']), ['reason' => '不雅內容'])->getContent();
        $item = substr($html, strpos($html, 'id="d' . $p->id . '"'));
        $item = substr($item, 0, strpos($item, '</article>'));
        $this->assertStringContainsString('<p class="notice" role="status">代禱事項〈代禱一〉隱藏了', $item);
        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'hide']), ['reason' => '騷擾或人身攻擊'])->assertRedirect();
        $this->assertNotNull($d->fresh()->hidden_at);
        $this->assertSame($admin->id, (int) $p->fresh()->hidden_by);
        $this->assertNotNull($c->fresh()->hidden_at);

        // 前台：別人看不到；作者看得到、有標示
        $this->actingAs($other)->get(route('diaries.show', $d))->assertNotFound();
        $this->actingAs($other)->get(route('diaries.show', $p))->assertNotFound();
        $mine = $this->actingAs($author)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString('管理員已隱藏', $mine);
        $this->assertStringContainsString('管理員已隱藏', $this->actingAs($author)->get('/')->assertOk()->getContent()); // 日記牆也有標示
        // 留言：日記恢復後，別人看不到被隱藏的留言，留言者自己看得到標示
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'unhide']), ['reason' => '誤判'])->assertRedirect();
        $this->assertNull($d->fresh()->hidden_at);
        $this->assertNull($d->fresh()->hidden_by);
        $third = $this->member('第三人');
        $this->assertStringNotContainsString('一則留言', $this->actingAs($third)->get(route('diaries.show', $d))->assertOk()->getContent());
        $own = $this->actingAs($other)->get(route('diaries.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString('一則留言', $own);
        $this->assertStringContainsString('管理員已隱藏', $own);

        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'unhide']), ['reason' => '誤判'])->assertRedirect();
        $this->assertStringContainsString('一則留言', $this->actingAs($third)->get(route('diaries.show', $d))->assertOk()->getContent());

        // 管理紀錄：對象是內容作者，原因有記
        $log = AdminAction::orderBy('id')->get(['admin_id', 'user_id', 'action', 'detail']);
        $this->assertSame(['content_hide', 'content_hide', 'content_hide', 'content_unhide', 'content_unhide'], $log->pluck('action')->all());
        $this->assertSame([$author->id, $author->id, $other->id, $author->id, $other->id], $log->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('prayer', $log[1]->detail['kind']);
        $this->assertSame('廣告或詐騙', $log[0]->detail['reason']);
        // 會員管理頁看得到這筆
        $this->assertStringContainsString('隱藏內容', $this->actingAs($admin)->get(route('admin.members.show', $author))->assertOk()->getContent());
    }

    public function test_reason_required_and_delete_needs_confirm(): void
    {
        $admin = $this->member('管理者', true);
        $author = $this->member('作者');
        $d = $this->diary($author, '要刪的');
        $c = $this->comment($d, $author, '要刪的留言');

        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'hide']), ['reason' => ' '])->assertSessionHasErrors('reason', null, 'd' . $d->id);
        $this->assertNull($d->fresh()->hidden_at);
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'delete']), ['reason' => '廣告', 'form' => 'delete'])->assertSessionHasErrors('confirm', null, 'd' . $d->id);
        $this->assertNotNull($d->fresh());
        // 回到頁面：刪除區塊是打開的、原因留在刪除表單（不是跑到隱藏表單）
        $html = $this->actingAs($admin)->followingRedirects()->post(route('admin.content.diary', [$d, 'delete']), ['reason' => '廣告', 'form' => 'delete'])->getContent();
        $this->assertMatchesRegularExpression('#<details class="content-delete"\s+open#', $html);
        $this->assertMatchesRegularExpression('#id="d' . $d->id . '-del-reason"[^>]*value="廣告"#s', $html);

        $this->actingAs($admin)->post(route('admin.content.comment', [$c, 'delete']), ['reason' => '廣告', 'confirm' => '1'])->assertRedirect();
        $this->assertNull($c->fresh());
        $this->actingAs($admin)->post(route('admin.content.diary', [$d, 'delete']), ['reason' => '廣告', 'confirm' => '1'])->assertRedirect();
        $this->assertNull(Diary::find($d->id));
        $this->assertSame(['content_delete', 'content_delete'], AdminAction::orderBy('id')->pluck('action')->all());
        $this->actingAs($author)->get(route('diaries.show', $d->id))->assertNotFound();
    }

    public function test_redirect_back_ignores_foreign_urls(): void
    {
        $admin = $this->member('管理者', true);
        $d = $this->diary($this->member('作者'), '日記');
        $r = $this->actingAs($admin)->withHeader('Referer', 'https://evil.example/')
            ->post(route('admin.content.diary', [$d, 'hide']), ['reason' => 'x', 'back' => 'q=日記&type=diary&next=https://evil.example/']);
        $loc = $r->headers->get('Location');
        $this->assertStringStartsWith(route('admin.content'), $loc);
        $this->assertStringNotContainsString('evil', $loc);
        $this->assertStringContainsString('type=diary', $loc);
    }

    public function test_filters_hidden_member_and_type(): void
    {
        $admin = $this->member('管理者', true);
        $a = $this->member('甲');
        $b = $this->member('乙');
        $d1 = $this->diary($a, '甲的日記');
        $this->diary($b, '乙的代禱', true);
        $d1->forceFill(['hidden_at' => now(), 'hidden_by' => $admin->id])->save();
        $this->diary($a, '甲的另一篇');

        $html = $this->actingAs($admin)->get(route('admin.content', ['hidden' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('甲的日記', $html);
        $this->assertStringNotContainsString('甲的另一篇', $html);
        $html = $this->actingAs($admin)->get(route('admin.content', ['member' => $b->id]))->assertOk()->getContent();
        $this->assertStringContainsString('乙的代禱', $html);
        $this->assertStringNotContainsString('甲的日記', $html);
        $html = $this->actingAs($admin)->get(route('admin.content', ['type' => 'prayer']))->assertOk()->getContent();
        $this->assertStringContainsString('乙的代禱', $html);
        $this->assertStringNotContainsString('甲的另一篇', $html);
        $html = $this->actingAs($admin)->get(route('admin.content', ['q' => '另一']))->assertOk()->getContent();
        $this->assertStringContainsString('甲的另一篇', $html);
        $this->assertStringNotContainsString('乙的代禱', $html);
    }
}
