<?php

namespace Tests\Feature;

use App\Models\AdminMemberNote;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

// 管理員對會員的內部備註（熊叔叔 12/19 TG；選甲＝一則一則累加、記誰何時寫、舊的不能改；只做新站）。Asana 1221672018784145
class AdminMemberNoteTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name = '會員', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    public function test_admins_add_notes_that_pile_up_newest_first_with_who_and_when(): void
    {
        $a1 = $this->member('小編甲', ['is_admin' => true]);
        $a2 = $this->member('小編乙', ['is_admin' => true]);
        $m = $this->member('被備註的人');

        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(20, 1));
        $this->actingAs($a1)->post("/admin/members/{$m->id}/notes", ['body' => "  第一則：12/19 來電說要改信箱\n已請他寄證明  "])
            ->assertRedirect(route('admin.members.show', $m) . '#notes-title')->assertSessionHas('status', '備註加上去了。');
        $this->travelTo(now()->setTime(20, 5));
        $this->actingAs($a2)->post("/admin/members/{$m->id}/notes", ['body' => '第二則：<b>證明</b>收到了']);

        $this->assertSame(2, AdminMemberNote::where('user_id', $m->id)->count());
        $first = AdminMemberNote::orderBy('id')->first();
        $this->assertSame("第一則：12/19 來電說要改信箱\n已請他寄證明", $first->body); // 前後空白去掉
        $this->assertSame($a1->id, $first->admin_id);

        $html = $this->actingAs($a1)->get("/admin/members/{$m->id}")->assertOk()->getContent();
        $this->assertStringContainsString('內部備註', $html);
        $this->assertStringContainsString('會員看不到', $html);
        $i2 = strpos($html, '第二則');
        $i1 = strpos($html, '第一則');
        $this->assertNotFalse($i1);
        $this->assertLessThan($i1, $i2, '新的要在上面');
        $this->assertStringContainsString('2026/12/19 20:05　小編乙', $html);
        $this->assertStringContainsString('2026/12/19 20:01　小編甲', $html);
        $this->assertStringContainsString('來電說要改信箱<br />', $html);
        $this->assertStringContainsString('&lt;b&gt;證明&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>證明</b>', $html);
    }

    public function test_empty_or_too_long_is_rejected(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $m = $this->member();
        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => '   '])->assertSessionHasErrorsIn('note', 'body');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => str_repeat('長', 1001)])->assertSessionHasErrorsIn('note', 'body');
        $this->assertSame(0, AdminMemberNote::count());
        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => str_repeat('長', 1000)])->assertSessionHasNoErrors();
        $this->assertSame(1, AdminMemberNote::count());
    }

    public function test_only_admins_and_members_never_see_notes(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $m = $this->member('本人');
        $other = $this->member('別人');
        $this->actingAs($m)->post("/admin/members/{$m->id}/notes", ['body' => '自己寫'])->assertForbidden();
        $this->actingAs($other)->post("/admin/members/{$m->id}/notes", ['body' => '別人寫'])->assertForbidden();
        $this->assertSame(0, AdminMemberNote::count());

        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => '祕密備註：疑似重複帳號']);
        $this->actingAs($m)->get(route('members.show', $m))->assertOk()->assertDontSee('祕密備註');
        $this->actingAs($other)->get(route('members.show', $m))->assertOk()->assertDontSee('祕密備註');
    }

    public function test_notes_cannot_be_edited_or_deleted(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true]);
        $m = $this->member();
        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => '原本的']);
        $n = AdminMemberNote::firstOrFail();

        // 沒有修改／刪除的路由
        foreach (Route::getRoutes() as $r) {
            if (str_contains($r->uri(), 'notes') && str_starts_with($r->uri(), 'admin/')) {
                $this->assertSame(['POST'], $r->methods(), $r->uri());
            }
        }
        // PUT／DELETE 沒有對應路由（站上有 fallback，所以是 404 不是 405）
        $this->assertGreaterThanOrEqual(400, $this->actingAs($admin)->put("/admin/members/{$m->id}/notes", ['body' => '改掉'])->status());
        $this->assertGreaterThanOrEqual(400, $this->actingAs($admin)->delete("/admin/members/{$m->id}/notes")->status());

        // 程式裡也擋
        try {
            $n->body = '改掉';
            $n->save();
            $this->fail('修改應該被擋');
        } catch (\LogicException) {
        }
        try {
            $n->delete();
            $this->fail('刪除應該被擋');
        } catch (\LogicException) {
        }
        $this->assertSame('原本的', AdminMemberNote::firstOrFail()->body);
    }

    public function test_notes_stay_after_member_is_deleted_by_admin(): void
    {
        $admin = $this->member('管理員', ['is_admin' => true, 'is_super_admin' => true]); // 代為註銷只有最高管理員能做
        $m = $this->member('要註銷的');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/notes", ['body' => '註銷前寫的']);
        $this->actingAs($admin)->post("/admin/members/{$m->id}/delete", ['reason' => '本人來信要求', 'confirm_id' => (string) $m->id]);
        $this->assertNotNull($m->fresh()->deleted_at, '這個測試要真的註銷成功才有意義');
        $this->assertSame(1, AdminMemberNote::where('user_id', $m->id)->count());
        $this->actingAs($admin)->get("/admin/members/{$m->id}")->assertOk()->assertSee('註銷前寫的');
    }
}
