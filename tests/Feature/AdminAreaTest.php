<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 管理介面獨立：會員站選單只留一個入口，管理頁有自己的選單（熊叔叔 2026-12-02；Asana 1221075338977629）
class AdminAreaTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, bool $admin = false): User
    {
        $u = User::factory()->create(['name' => $name]);
        if ($admin) {
            $u->forceFill(['is_admin' => true])->save();
        }
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u;
    }

    public function test_member_site_menu_shows_single_admin_entry_for_admins_only(): void
    {
        $admin = $this->member('管理員', true);
        $html = $this->actingAs($admin)->get(route('members.index'))->assertOk()->getContent();
        $this->assertStringContainsString('href="' . route('admin.home') . '"', $html);
        $this->assertStringContainsString('管理後台', $html);
        // 九項管理功能不再出現在會員站選單
        $this->assertStringNotContainsString('href="' . route('admin.photos') . '"', $html);
        $this->assertStringNotContainsString('href="' . route('admin.reports') . '"', $html);
        $this->assertStringNotContainsString('admin-area', $html);

        $plain = $this->actingAs($this->member('一般會員'))->get(route('members.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('admin.home'), $plain);
        $this->assertStringNotContainsString('管理後台', $plain);
    }

    public function test_admin_pages_use_admin_menu_with_way_back(): void
    {
        $admin = $this->member('管理員', true);
        $html = $this->actingAs($admin)->get(route('admin.members'))->assertOk()->getContent();
        $this->assertStringContainsString('admin-area', $html);
        $this->assertStringContainsString('aria-label="管理後台選單"', $html);
        foreach (['admin.home', 'admin.members', 'admin.feedback', 'admin.photos', 'admin.contacts', 'admin.news', 'admin.meetups', 'admin.love-stories', 'admin.verifications', 'admin.reports'] as $r) {
            $this->assertStringContainsString('href="' . route($r) . '"', $html, $r);
        }
        $this->assertStringContainsString('回會員站', $html);
        $this->assertMatchesRegularExpression('/href="' . preg_quote(route('admin.members'), '/') . '"\s+aria-current="page"/', $html);
        // 會員站的項目不在管理選單裡
        $this->assertStringNotContainsString('href="' . route('gifts.index') . '"', $html);
    }

    // 每一個要處理的項目：各放一筆，首頁和選單都要看得到；沒有的寫 0
    public function test_every_queue_shows_its_number_and_zero_is_written(): void
    {
        $admin = $this->member('管理員', true);
        $zero = ['則還沒處理', '張待審核', '封還沒處理', '篇待審核', '件待審核', '件還沒處理'];
        $page = $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('現在沒有等著處理的事');
        foreach ($zero as $unit) {
            $page->assertSeeText('0 ' . $unit);
        }
        $this->assertSame(6, substr_count($page->getContent(), 'class="admin-card-todo"'), '會員管理、公告這種沒有要處理的不寫數字');

        foreach ([1, 2] as $i) {
            $this->member("等審照片{$i}")->profile()->updateOrCreate([], [])->forceFill(['photo_review_path' => "x{$i}.jpg", 'photo_review_status' => 'pending'])->save();
        }
        $m = new \App\Models\ContactMessage();
        $m->forceFill(['name' => '訪客', 'subject' => '問題', 'email' => 'a@example.invalid', 'body' => '請問'])->save();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('現在有 3 件等著處理')
            ->assertSeeText('2 張待審核')->assertSeeText('1 封還沒處理')->assertSeeText('0 則還沒處理');
        $this->actingAs($admin)->get('/admin/photos')->assertSee('待審核 2 張'); // 兩頁數字要一樣

        $m->forceFill(['handled_at' => now()])->save();
        $this->actingAs($admin)->get('/admin')->assertSeeText('0 封還沒處理')->assertSee('現在有 2 件等著處理');
    }

    // 後台左邊選單：有要處理的寫件數（跟總覽同一個數字），0 件和沒有要處理的項目不寫
    public function test_admin_side_menu_shows_the_same_numbers(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Profile::create(['user_id' => $admin->id, 'gender' => '女']);
        $menu = function () use ($admin): array {
            $html = $this->actingAs($admin)->get(route('admin.news'))->assertOk()->getContent();
            $nav = explode('</ul>', explode('side-menu-admin">', $html)[1])[0];
            preg_match_all('#<li><a [^>]*>(.*?)</a></li>#s', $nav, $m);

            return array_map(fn ($t) => trim(strip_tags($t)), $m[1]);
        };
        $this->assertSame(['總覽', '會員管理', '回報', '審核照片', '來信', '公告', '約會紀錄', '愛的見證審核', '審核認證', '內容管理', '現況統計', '檢舉'], $menu());

        foreach (['a.jpg', 'b.jpg'] as $f) {
            Profile::create(['user_id' => User::factory()->create()->id, 'gender' => '男'])->forceFill(['photo_review_status' => 'pending', 'photo_review_path' => $f])->save();
        }
        $now = $menu();
        $this->assertSame('審核照片（2 張待審核）', $now[3]);
        $this->assertContains('來信', $now);
        $this->assertCount(1, array_filter($now, fn ($t) => str_contains($t, '（')));
    }

    public function test_dashboard_lists_items_and_pending_counts(): void
    {
        $admin = $this->member('管理員', true);
        $f = new Feedback();
        $f->forceFill(['user_id' => null, 'email' => '', 'kind' => 'problem', 'body' => '登不進去', 'page' => '/login', 'user_agent' => 't', 'screen' => '', 'context' => '', 'status' => 'open'])->save();

        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('管理後台')->assertSee('現在有 1 件等著處理')->assertSeeText('1 則還沒處理')
            ->assertSee('會員管理')->assertSee('檢舉');

        $this->actingAs($this->member('一般會員'))->get('/admin')->assertForbidden();
    }
}
