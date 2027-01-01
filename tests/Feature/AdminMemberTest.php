<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 後台：會員搜尋與管理（上線前檢測表 D-02；熊叔叔 11/2 TG：只做停權、垃圾帳號用停權寫原因）
class AdminMemberTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name = '會員', array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    private function admin(): User
    {
        return $this->member('管理員', ['is_admin' => true]);
    }

    public function test_only_admin_can_open(): void
    {
        $m = $this->member();
        $this->actingAs($m)->get('/admin/members')->assertForbidden();
        $this->actingAs($m)->get("/admin/members/{$m->id}")->assertForbidden();
        $this->actingAs($m)->post("/admin/members/{$m->id}/suspend", ['reason' => '垃圾帳號'])->assertForbidden();
        $this->assertNull($m->fresh()->suspended_at);

        $this->actingAs($this->admin())->get('/admin/members')->assertOk()->assertSee('會員管理')->assertSee(route('admin.members'), false);
    }

    public function test_search_by_id_legacy_id_email_name_phone(): void
    {
        $admin = $this->admin();
        $a = $this->member('甲小芯', ['email' => 'alpha@example.com', 'legacy_id' => 1012345, 'phone' => '0912345678']);
        $b = $this->member('乙會員', ['email' => 'beta@example.com']);

        // 2026-11-17：後台顯示「#71」，照抄（含全形＃、中間空白）也要找得到
        foreach ([(string) $a->id, '#' . $a->id, '＃' . $a->id, '# ' . $a->id, '1012345', 'alpha@', '小芯', '0912345'] as $q) {
            $this->actingAs($admin)->get('/admin/members?q=' . urlencode($q))->assertOk()
                ->assertSee('甲小芯')->assertDontSee('乙會員');
        }
        // % 和 _ 是一般字元，不是萬用字元
        $this->actingAs($admin)->get('/admin/members?q=' . urlencode('%'))->assertOk()->assertSee('找不到符合的會員');
    }

    public function test_points_on_self_shows_chinese_422_page(): void
    {
        // 2026-11-17 Asana 1220377223503375：abort(422, 中文) 要顯示我們的中文頁，不是 Laravel 英文預設頁
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/members/' . $admin->id . '/points', ['amount' => 1, 'reason' => '測試'])
            ->assertStatus(422)->assertSee('這個動作不能做')->assertSee('不能幫自己加減點')->assertDontSee('Unprocessable');
    }

    public function test_suspend_hides_member_and_blocks_login(): void
    {
        $admin = $this->admin();
        $bad = $this->member('可疑的人');
        $other = $this->member('其他會員');

        $this->actingAs($admin)->post("/admin/members/{$bad->id}/suspend", ['reason' => ''])
            ->assertSessionHasErrors('reason', null, 'suspend');
        $this->actingAs($admin)->post("/admin/members/{$bad->id}/suspend", ['reason' => '垃圾帳號'])
            ->assertRedirect(route('admin.members.show', $bad));

        $bad->refresh();
        $this->assertNotNull($bad->suspended_at);
        $this->assertSame('垃圾帳號', $bad->suspended_reason);
        $this->assertFalse($bad->is_active);
        $this->assertTrue($bad->suspend_prev_active);
        $this->assertDatabaseHas('admin_actions', ['admin_id' => $admin->id, 'user_id' => $bad->id, 'action' => 'suspend']);

        // 別人看不到；管理員看得到
        $this->actingAs($other)->get("/members/{$bad->id}")->assertNotFound();
        $this->actingAs($admin)->get("/members/{$bad->id}")->assertOk();
        // 列表篩選「停權中」看得到他
        $this->actingAs($admin)->get('/admin/members?filter=suspended')->assertSee('可疑的人')->assertDontSee('其他會員');

        // 已經登入的：下一個請求就被登出
        $this->actingAs($bad)->get('/diaries')->assertRedirect(route('login'));
        $this->assertGuest();

        // 登入頁：密碼對也不能登入
        $this->post('/login', ['email' => $bad->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_unsuspend_restores_previous_active_setting(): void
    {
        $admin = $this->admin();
        $a = $this->member('原本啟用');
        $b = $this->member('原本自己暫停', ['is_active' => false]);
        foreach ([$a, $b] as $u) {
            $this->actingAs($admin)->post("/admin/members/{$u->id}/suspend", ['reason' => '騷擾其他會員']);
            $this->actingAs($admin)->post("/admin/members/{$u->id}/unsuspend")->assertRedirect(route('admin.members.show', $u));
        }
        $this->assertNull($a->fresh()->suspended_at);
        $this->assertTrue($a->fresh()->is_active);
        $this->assertNull($b->fresh()->suspended_at);
        $this->assertFalse($b->fresh()->is_active); // 會員自己關的，解除停權不幫他打開
        $this->assertSame(2, AdminAction::where('action', 'unsuspend')->count());

        // 解除後可以登入（先把管理員登出，不然 /login 會直接轉走）
        auth()->logout();
        $this->post('/login', ['email' => $a->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($a);
    }

    public function test_cannot_suspend_admin_or_deleted(): void
    {
        $admin = $this->admin();
        $other = $this->member('另一位管理員', ['is_admin' => true]);
        $gone = $this->member('已註銷會員', ['deleted_at' => now(), 'is_active' => false]);
        $this->actingAs($admin)->post("/admin/members/{$other->id}/suspend", ['reason' => '垃圾帳號'])->assertStatus(422);
        $this->actingAs($admin)->post("/admin/members/{$gone->id}/suspend", ['reason' => '垃圾帳號'])->assertStatus(422);
        $this->assertNull($other->fresh()->suspended_at);
        $this->assertNull($gone->fresh()->suspended_at);
    }

    public function test_admin_can_set_married_but_members_cannot(): void
    {
        $admin = $this->admin();
        $m = $this->member('要結婚的人');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/marital", ['marital' => '已婚', 'note' => '見證通過'])
            ->assertRedirect(route('admin.members.show', $m));
        $this->assertSame('已婚', $m->profile->fresh()->marital);
        $this->assertDatabaseHas('admin_actions', ['user_id' => $m->id, 'action' => 'marital']);
        $this->actingAs($admin)->post("/admin/members/{$m->id}/marital", ['marital' => '亂填'])->assertSessionHasErrors('marital', null, 'marital');
        $this->assertSame('已婚', $m->profile->fresh()->marital);

        // 會員自己的選單沒有「已婚」
        $this->assertNotContains('已婚', \App\Support\ProfileOptions::MARITAL);
    }

    public function test_points_adjust_with_reason(): void
    {
        $admin = $this->admin();
        $m = $this->member('拿點數的人');

        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => 15, 'reason' => '活動補發'])->assertRedirect();
        $this->assertSame(15, $m->fresh()->points);
        $this->assertDatabaseHas('point_transactions', ['user_id' => $m->id, 'type' => 'admin', 'amount' => 15, 'label' => '管理員調整：活動補發']);

        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => -5, 'reason' => '更正'])->assertRedirect();
        $this->assertSame(10, $m->fresh()->points);

        // 扣到變負的：不扣
        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => -11, 'reason' => '更正'])->assertSessionHasErrors('amount', null, 'points');
        $this->assertSame(10, $m->fresh()->points);
        // 0、沒有原因、超過 1000：不收
        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => 0, 'reason' => '更正'])->assertSessionHasErrors('amount', null, 'points');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => 5, 'reason' => ''])->assertSessionHasErrors('reason', null, 'points');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/points", ['amount' => 1001, 'reason' => '太多'])->assertSessionHasErrors('amount', null, 'points');
        $this->assertSame(10, $m->fresh()->points);
        $this->assertSame(2, DB::table('point_transactions')->where('user_id', $m->id)->where('type', 'admin')->count());
        $this->assertSame(2, AdminAction::where('user_id', $m->id)->where('action', 'points')->count());

        // 會員自己的積點紀錄看得到原因
        $this->actingAs($m)->get(route('center.points', ['tab' => 'records']))->assertSee('管理員調整：活動補發');
    }

    public function test_rename_and_log_shown_on_member_page(): void
    {
        $admin = $this->admin();
        $m = $this->member("O'Brien");
        $this->actingAs($admin)->post("/admin/members/{$m->id}/rename", ['name' => str_repeat('長', 21)])->assertSessionHasErrors('name', null, 'rename');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/rename", ['name' => '新暱稱'])->assertRedirect(route('admin.members.show', $m));
        $this->assertSame('新暱稱', $m->fresh()->name);

        $this->actingAs($admin)->get("/admin/members/{$m->id}")->assertOk()
            ->assertSee('管理紀錄')->assertSee('改暱稱')->assertSee("O'Brien → 新暱稱")
            ->assertSee('婚姻狀況')->assertSee('加減愛諾積點');
    }

    // 熊叔叔 11/2 TG：設定管理員要在後台，不能像舊站寫死；只有最高管理員可以設定
    public function test_only_super_admin_can_change_roles(): void
    {
        $super = $this->member('最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
        $admin = $this->admin();
        $m = $this->member('要當管理員的人');

        // 一般管理員：看得到區塊，但不能改
        $this->actingAs($admin)->get("/admin/members/{$m->id}")->assertSee('只有最高管理員可以改')->assertDontSee('設為管理員</button>', false);
        $this->actingAs($admin)->post("/admin/members/{$m->id}/role", ['change' => 'admin_on'])->assertForbidden();
        $this->assertFalse($m->fresh()->is_admin);

        // 最高管理員：設為管理員 → 可以進後台
        $this->actingAs($super)->get("/admin/members/{$m->id}")->assertSee('設為管理員</button>', false);
        $this->actingAs($super)->post("/admin/members/{$m->id}/role", ['change' => 'admin_on'])->assertRedirect(route('admin.members.show', $m));
        $this->assertTrue($m->fresh()->is_admin);
        $this->actingAs($m->fresh())->get('/admin/members')->assertOk();
        // 設為最高管理員、再取消管理員（最高管理員一起拿掉）
        $this->actingAs($super)->post("/admin/members/{$m->id}/role", ['change' => 'super_on']);
        $this->assertTrue($m->fresh()->is_super_admin);
        $this->actingAs($super)->post("/admin/members/{$m->id}/role", ['change' => 'admin_off']);
        $this->assertFalse($m->fresh()->is_admin);
        $this->assertFalse($m->fresh()->is_super_admin);
        $this->actingAs($m->fresh())->get('/admin/members')->assertForbidden();
        $this->assertSame(3, AdminAction::where('user_id', $m->id)->where('action', 'role')->count());
        $this->actingAs($super)->get("/admin/members/{$m->id}")->assertSee('改管理員權限')->assertSee('設為最高管理員');

        // 亂送的值不收
        $this->actingAs($super)->post("/admin/members/{$m->id}/role", ['change' => 'root'])->assertSessionHasErrors('change', null, 'role');
    }

    public function test_role_guards_self_last_and_suspended(): void
    {
        $super = $this->member('唯一的最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
        // 不能改自己
        $this->actingAs($super)->post("/admin/members/{$super->id}/role", ['change' => 'admin_off'])->assertStatus(422);
        $this->assertTrue($super->fresh()->is_super_admin);
        $this->actingAs($super)->get("/admin/members/{$super->id}")->assertSee('不能改自己的權限');

        // 停權中的不能設成管理員
        $bad = $this->member('停權的人', ['suspended_at' => now(), 'suspended_reason' => '垃圾帳號', 'is_active' => false]);
        $this->actingAs($super)->post("/admin/members/{$bad->id}/role", ['change' => 'admin_on']);
        $this->assertFalse($bad->fresh()->is_admin);

        // 有兩位最高管理員時，可以取消另一位；取消後他就不能再改別人。（「最後一位」的檢查是保險：要改別人的人自己一定是最高管理員，正常操作碰不到）
        $other = $this->member('第二位', ['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($other)->post("/admin/members/{$super->id}/role", ['change' => 'super_off'])->assertRedirect();
        $this->assertFalse($super->fresh()->is_super_admin); // 還有 $other，可以取消
        $this->actingAs($super->fresh())->post("/admin/members/{$other->id}/role", ['change' => 'super_off'])->assertForbidden(); // $super 已經不是最高
        $this->actingAs($other)->post("/admin/members/{$other->id}/role", ['change' => 'super_off'])->assertStatus(422); // 自己
        $this->assertTrue($other->fresh()->is_super_admin);
    }

    public function test_set_admin_command_super_option(): void
    {
        $m = $this->member('熊叔叔', ['email' => 'bear@example.com']);
        $this->artisan('user:admin', ['email' => 'bear@example.com', '--super' => true])->assertSuccessful();
        $this->assertTrue($m->fresh()->is_admin);
        $this->assertTrue($m->fresh()->is_super_admin);
        $this->artisan('user:admin', ['email' => 'bear@example.com'])->assertSuccessful(); // 沒帶 --super：不會把最高拿掉
        $this->assertTrue($m->fresh()->is_super_admin);
        $this->artisan('user:admin', ['email' => 'bear@example.com', '--off' => true])->assertSuccessful();
        $this->assertFalse($m->fresh()->is_admin);
        $this->assertFalse($m->fresh()->is_super_admin);
    }

    // 兩面審查 11/2：已婚是管理員設的，會員自己改個人資料時要能原樣存回去；沒結婚的人不能自己選已婚
    public function test_married_member_can_still_save_own_profile(): void
    {
        $admin = $this->admin();
        $m = $this->member('已婚的人');
        $this->actingAs($admin)->post("/admin/members/{$m->id}/marital", ['marital' => '已婚']);
        $this->actingAs($m->fresh())->get('/me/edit')->assertOk()->assertSee('<option value="已婚"', false);
        $this->actingAs($m->fresh())->put('/me', $this->profileForm(['marital' => '已婚']))->assertSessionHasNoErrors();
        $this->assertSame('已婚', $m->profile->fresh()->marital);

        $single = $this->member('單身的人');
        $this->actingAs($single)->get('/me/edit')->assertDontSee('<option value="已婚"', false);
        $this->actingAs($single)->put('/me', $this->profileForm(['marital' => '已婚']))->assertSessionHasErrors('marital');
    }

    public function test_phone_search_ignores_dashes_and_spaces(): void
    {
        $admin = $this->admin();
        $this->member('有手機的人', ['phone' => '0912345678']);
        $this->member('別人');
        foreach (['0912-345-678', '0912 345 678', '345678'] as $q) {
            $this->actingAs($admin)->get('/admin/members?q=' . urlencode($q))->assertSee('有手機的人')->assertDontSee('別人');
        }
    }

    public function test_admin_cannot_adjust_own_points(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/members/{$admin->id}/points", ['amount' => 100, 'reason' => '自己加'])->assertStatus(422);
        // 不看餘額（每日登入會 +1），看有沒有「管理員調整」的紀錄
        $this->assertSame(0, DB::table("point_transactions")->where("user_id", $admin->id)->where("type", "admin")->count());
        $this->actingAs($admin)->get("/admin/members/{$admin->id}")->assertSee('不能幫自己加減點');
    }

    // 2026-11-26 小芯（Asana 1220690700083353）：代為註銷
    private function superAdmin(): User
    {
        return $this->member('最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
    }

    public function test_super_admin_deletes_member_keeps_id_and_records_who(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $super = $this->superAdmin();
        $m = $this->member('要刪除的會員', ['email' => 'gone@example.com', 'phone' => '0911222333']);
        $m->diaries()->create(['title' => '日記', 'body' => 'b', 'visibility' => 'public', 'published_on' => now()->toDateString()]);

        $this->actingAs($super)->post("/admin/members/{$m->id}/delete", ['reason' => '會員來信要求刪除帳號', 'confirm_id' => (string) $m->id])
            ->assertRedirect(route('admin.members.show', $m));

        $m->refresh();
        $this->assertNotNull($m->deleted_at);
        $this->assertSame('已註銷會員', $m->name);
        $this->assertSame('deleted-' . $m->id . '@deleted.invalid', $m->email);
        $this->assertNull($m->phone);
        $this->assertFalse($m->is_active);
        $this->assertNull($m->profile()->first());
        $this->assertSame(0, \App\Models\Diary::where('user_id', $m->id)->count());
        $this->assertDatabaseHas('users', ['id' => $m->id]); // 會員編號留著
        $this->assertDatabaseHas('account_deletions', ['user_id' => $m->id, 'deleted_by' => $super->id, 'reason' => '會員來信要求刪除帳號']);
        $this->assertDatabaseHas('admin_actions', ['admin_id' => $super->id, 'user_id' => $m->id, 'action' => 'delete']);
        \Illuminate\Support\Facades\Notification::assertSentOnDemand(\App\Notifications\AccountDeleted::class);

        // 後台會員頁：註銷時間、誰做的、管理紀錄
        $this->actingAs($super)->get("/admin/members/{$m->id}")->assertOk()
            ->assertSee('註銷時間')->assertSee('最高管理員（#' . $super->id . '）代為註銷', false)
            ->assertSee('會員來信要求刪除帳號')->assertDontSee('delete-confirm-id');

        // 再送一次：不會清第二次、不會多一筆
        $this->actingAs($super)->post("/admin/members/{$m->id}/delete", ['reason' => '再按一次', 'confirm_id' => (string) $m->id])
            ->assertSessionHas('status', '這個帳號已經註銷了。');
        $this->assertSame(1, DB::table('account_deletions')->where('user_id', $m->id)->count());
        $this->assertSame(1, AdminAction::where('user_id', $m->id)->where('action', 'delete')->count());
    }

    public function test_delete_member_guards(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        $m = $this->member('一般會員');
        $ok = ['reason' => '會員來信要求刪除帳號', 'confirm_id' => (string) $m->id];

        // 一般管理員不行、頁面也看不到表單
        $this->actingAs($admin)->post("/admin/members/{$m->id}/delete", $ok)->assertForbidden();
        $this->actingAs($admin)->get("/admin/members/{$m->id}")->assertDontSee('delete-confirm-id');
        // 自己、管理員帳號不行
        $this->actingAs($super)->post("/admin/members/{$super->id}/delete", ['reason' => '測試測試', 'confirm_id' => (string) $super->id])->assertStatus(422);
        $this->actingAs($super)->post("/admin/members/{$admin->id}/delete", ['reason' => '測試測試', 'confirm_id' => (string) $admin->id])->assertStatus(422);
        // 原因沒填、編號打錯
        $this->actingAs($super)->post("/admin/members/{$m->id}/delete", ['reason' => '', 'confirm_id' => (string) $m->id])
            ->assertSessionHasErrors('reason', null, 'delete');
        $this->actingAs($super)->post("/admin/members/{$m->id}/delete", ['reason' => '會員來信要求刪除帳號', 'confirm_id' => (string) ($m->id + 1)])
            ->assertSessionHasErrors('confirm_id', null, 'delete');

        foreach ([$m, $super, $admin] as $u) {
            $this->assertNull($u->fresh()->deleted_at);
        }
        $this->assertSame(0, DB::table('account_deletions')->count());
        // 最高管理員看得到表單
        $this->actingAs($super)->get("/admin/members/{$m->id}")->assertSee('delete-confirm-id');
    }

    // 2026-11-26 小芯（小布審查）：被代為註銷的人，開著的瀏覽器下一個請求就被登出；sessions 表裡他的列也清掉
    public function test_deleted_member_existing_session_is_logged_out(): void
    {
        $super = $this->superAdmin();
        $a = $this->member('會被註銷的人');
        $this->actingAs($a)->get(route('center.account'))->assertOk(); // 先確認是登入狀態
        DB::table('sessions')->insert(['id' => 'other-device-a', 'user_id' => $a->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($super)->post("/admin/members/{$a->id}/delete", ['reason' => '會員來信要求刪除帳號', 'confirm_id' => (string) $a->id]);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $a->id)->count());

        // 公開頁（首頁）沒有 auth.session，換密碼擋不到：要靠 LogoutSuspended 登出，不然每日登入積點、回饋會記回這個帳號
        $this->actingAs($a->fresh())->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, DB::table('point_transactions')->where('user_id', $a->id)->count());
        $this->actingAs($a->fresh())->get(route('center.account'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->followRedirects($this->actingAs($a->fresh())->get(route('center.account')))->assertSee('這個帳號已經註銷了');
    }

    public function test_self_delete_records_self_as_deleted_by(): void
    {
        $m = $this->member('自己註銷的會員');
        DB::table('sessions')->insert(['id' => 'other-device-m', 'user_id' => $m->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs($m)->delete(route('settings.destroy'), ['current_password' => 'password', 'reason' => '找到對象了，謝謝愛諾園', 'confirm' => '1'])
            ->assertRedirect(route('home'));
        $this->assertNotNull($m->fresh()->deleted_at);
        $this->assertDatabaseHas('account_deletions', ['user_id' => $m->id, 'deleted_by' => $m->id]);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $m->id)->count()); // 手機、別台電腦的登入也失效
        $this->assertGuest();
        $this->actingAs($this->superAdmin())->get("/admin/members/{$m->id}")->assertSee('本人註銷');
    }

    public function test_deleted_super_admin_loses_super(): void
    {
        $super = $this->member('要註銷的最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($super)->delete(route('settings.destroy'), ['current_password' => 'password', 'reason' => '測試註銷的時候要把權限拿掉', 'confirm' => '1']);
        $this->assertNotNull($super->fresh()->deleted_at);
        $this->assertFalse($super->fresh()->is_admin);
        $this->assertFalse($super->fresh()->is_super_admin);
    }

    // 熊叔叔 11/2 TG 選甲：最高管理員的資料只有最高管理員能改
    public function test_admin_cannot_edit_super_admin_data(): void
    {
        $admin = $this->admin();
        $super = $this->member('最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($admin)->post("/admin/members/{$super->id}/rename", ['name' => '被改了'])->assertForbidden();
        $this->actingAs($admin)->post("/admin/members/{$super->id}/points", ['amount' => 10, 'reason' => '亂加'])->assertForbidden();
        $this->actingAs($admin)->post("/admin/members/{$super->id}/marital", ['marital' => '離婚'])->assertForbidden();
        $this->assertSame('最高管理員', $super->fresh()->name);
        $this->actingAs($admin)->get("/admin/members/{$super->id}")->assertOk()->assertSee('只有最高管理員能改')
            ->assertDontSee('id="rename-name"', false)->assertDontSee('id="points-amount"', false);

        // 另一位最高管理員可以改
        $super2 = $this->member('第二位最高管理員', ['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($super2)->post("/admin/members/{$super->id}/rename", ['name' => '改好了'])->assertRedirect();
        $this->assertSame('改好了', $super->fresh()->name);
        // 一般管理員改一般管理員照常可以
        $other = $this->admin();
        $this->actingAs($admin)->post("/admin/members/{$other->id}/rename", ['name' => '一般的'])->assertRedirect();
        $this->assertSame('一般的', $other->fresh()->name);
    }

    public function test_nickname_never_goes_into_confirm_script(): void
    {
        $admin = $this->admin();
        $m = $this->member("x');alert(1);//");
        $html = $this->actingAs($admin)->get("/admin/members/{$m->id}")->assertOk()->getContent();
        // confirm() 裡只有固定文字
        $this->assertSame(0, preg_match('/confirm\([^)]*alert/', $html));
        // 2026-12-01 停用／停權擇一之後，確認文字改成依選的種類組出來，仍然只有固定文字、沒有暱稱
        $this->assertStringContainsString("return confirm('確定要' + (k.value === 'hold' ? '停用' : '停權') + '這位會員嗎？')", $html);
    }

    // 開站後（2027-01-01）：舊站帶過來的停權／停用，在新站後台解除（舊站後台只能看、同步停掉，沒有別的地方可以解除）
    public function test_can_unsuspend_member_suspended_by_legacy_site(): void
    {
        $admin = $this->admin();
        foreach ([-12 => 'hold', -2 => 'ban', -1 => null] as $legacy => $kind) {
            $u = $this->member('舊站停的人' . abs($legacy));
            $u->forceFill(['legacy_id' => 1012300 + abs($legacy), 'legacy_status' => $legacy, 'suspended_at' => now(), 'suspended_reason' => '舊站原因',
                'suspend_kind' => $kind, 'suspend_prev_active' => null, 'is_active' => false])->save();
            $this->assertTrue($u->fresh()->legacyBlocked());

            $this->actingAs($admin)->get(route('admin.members.show', $u))->assertOk()
                ->assertSee('從舊站帶過來的狀態')->assertDontSee('公測期間')->assertSee(route('admin.members.unsuspend', $u), false);
            $this->actingAs($admin)->post("/admin/members/{$u->id}/unsuspend")->assertRedirect(route('admin.members.show', $u))
                ->assertSessionHas('status', fn ($s) => str_contains($s, '已經解除停權'));
            $f = $u->fresh();
            $this->assertNull($f->suspended_at);
            $this->assertTrue($f->is_active);
            $this->assertSame(2, (int) $f->legacy_status);
            $this->assertFalse($f->legacyBlocked());
            $log = AdminAction::where('action', 'unsuspend')->where('user_id', $u->id)->sole();
            $this->assertSame($legacy, $log->detail['was_legacy_status'], '舊站原值留在紀錄裡');
        }
    }

    // 一般會員、沒登入的人不能解除；新站自己停的，舊站狀態不動
    public function test_unsuspend_needs_admin_and_keeps_normal_legacy_status(): void
    {
        $u = $this->member('新站停的人');
        $u->forceFill(['legacy_id' => 1012399, 'legacy_status' => 4, 'suspended_at' => now(), 'suspended_reason' => '測試', 'is_active' => false])->save();
        $this->post("/admin/members/{$u->id}/unsuspend");
        $this->actingAs($this->member('路人'))->post("/admin/members/{$u->id}/unsuspend");
        $this->assertNotNull($u->fresh()->suspended_at, '不是管理員，解除不了');

        $this->actingAs($this->admin())->post("/admin/members/{$u->id}/unsuspend")->assertRedirect();
        $this->assertNull($u->fresh()->suspended_at);
        $this->assertSame(4, (int) $u->fresh()->legacy_status);
    }

    // 管理員不用過手機認證就能進後台（熊叔叔 2026-12-02「手機認證要直接放行」）；一般會員照舊要
    public function test_admin_skips_phone_verification(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['phone_verified_at' => null, 'phone' => null])->save();
        $this->actingAs($admin)->get('/admin/members')->assertOk();

        $m = $this->member('沒認證手機的會員');
        $m->forceFill(['phone_verified_at' => null, 'phone' => null])->save();
        $this->actingAs($m)->get('/members')->assertRedirect(route('phone.notice'));
    }

    // 後台手動通過手機認證（舊站有的功能；熊叔叔 2026-12-02）
    public function test_admin_can_manually_pass_phone_verification(): void
    {
        $admin = $this->admin();
        $m = $this->member('收不到簡訊的人');
        $m->forceFill(['phone_verified_at' => null, 'phone' => null, 'phone_pending' => '0912345678'])->save();

        $this->actingAs($admin)->get(route('admin.members.show', $m))->assertOk()->assertSee('手動通過手機認證')->assertSee('0912345678');
        // 核對方式必填
        $this->actingAs($admin)->post(route('admin.members.phone-verify', $m), [])->assertSessionHasErrorsIn('phone', ['note']);
        $this->assertNull($m->fresh()->phone_verified_at);

        $this->actingAs($admin)->post(route('admin.members.phone-verify', $m), ['note' => '來訊號碼相同', 'checked_phone' => '0912345678'])->assertRedirect(route('admin.members.show', $m));
        $f = $m->fresh();
        $this->assertNotNull($f->phone_verified_at);
        $this->assertNotNull($f->phone_manual_at);
        $this->assertSame('0912345678', $f->phone, '會員在認證頁填的號碼成為他的號碼');
        $this->assertNull($f->phone_pending);
        $this->assertSame(1, AdminAction::where('action', 'phone_verify')->where('user_id', $m->id)->count());
        // 會員可以用會員功能了
        $this->actingAs($f)->get('/members')->assertOk();
        // 已經有效：再按不會多一筆紀錄
        $this->actingAs($admin)->post(route('admin.members.phone-verify', $m), ['note' => '再按一次', 'checked_phone' => '0912345678'])->assertRedirect();
        $this->assertSame(1, AdminAction::where('action', 'phone_verify')->count());
        // 一般會員不能用這條
        $this->actingAs($this->member('路人'))->post(route('admin.members.phone-verify', $m), ['note' => 'x', 'checked_phone' => '0912345678'])->assertForbidden();
    }

    // 號碼重複或沒填號碼：不通過，申請留著
    public function test_manual_pass_refused_when_number_taken_or_missing(): void
    {
        $admin = $this->admin();
        $owner = $this->member('號碼的主人');
        $owner->forceFill(['phone' => '0987654321'])->save();
        foreach ([null, '0911222333'] as $old) { // 沒認證過的、認證過期換號碼的
            $m = $this->member('填了別人號碼的人');
            $m->forceFill(['phone_verified_at' => null, 'phone' => $old, 'phone_pending' => '0987654321'])->save();
            $url = route('admin.members.show', $m);
            $this->actingAs($admin)->get($url)->assertOk()->assertSee('這個號碼已經是別的帳號認證過的')
                ->assertSee('#' . $owner->id . ' 號碼的主人')->assertDontSee('手動通過手機認證</button>', false);
            $this->followingRedirects()->post(route('admin.members.phone-verify', $m), ['note' => '電話確認', 'checked_phone' => '0987654321'])
                ->assertOk()->assertSee('沒有通過：這個號碼已經是別的帳號認證過的');
            $f = $m->fresh();
            $this->assertNull($f->phone_verified_at);
            $this->assertSame($old, $f->phone);
            $this->assertSame('0987654321', $f->phone_pending, '申請留著');
        }

        $n = $this->member('沒填過號碼的人');
        $n->forceFill(['phone_verified_at' => null, 'phone' => null, 'phone_pending' => null])->save();
        $this->get(route('admin.members.show', $n))->assertOk()->assertSee('他還沒有填手機號碼')->assertDontSee('手動通過手機認證</button>', false);
        foreach ([[], ['checked_phone' => '0900000000']] as $extra) {
            $this->post(route('admin.members.phone-verify', $n), ['note' => '電話確認'] + $extra)->assertSessionHasErrorsIn('phone', ['checked_phone']);
        }
        $this->assertNull($n->fresh()->phone_verified_at);
        $this->assertSame(0, AdminAction::where('action', 'phone_verify')->count());
    }

    // 查完到寫入之間，別的帳號剛好認證了同一支（唯一索引擋下）：整筆退回、申請留著、不留操作紀錄
    public function test_manual_pass_rolls_back_when_number_is_taken_at_the_last_moment(): void
    {
        $admin = $this->admin();
        $other = $this->member('搶先的人');
        $m = $this->member('慢一步的人');
        $m->forceFill(['phone_verified_at' => null, 'phone' => null, 'phone_pending' => '0987000111'])->save();
        User::updating(function (User $u) use ($m, $other) {
            if ($u->id === $m->id && $u->isDirty('phone_manual_at')) {
                \Illuminate\Support\Facades\DB::table('users')->where('id', $other->id)->update(['phone' => '0987000111']);
            }
        });
        $this->actingAs($admin)->followingRedirects()->post(route('admin.members.phone-verify', $m), ['note' => '電話確認', 'checked_phone' => '0987000111'])
            ->assertOk()->assertSee('沒有通過：這個號碼已經是別的帳號認證過的');
        $f = $m->fresh();
        $this->assertNull($f->phone_verified_at);
        $this->assertNull($f->phone);
        $this->assertSame('0987000111', $f->phone_pending);
        $this->assertSame(0, AdminAction::where('action', 'phone_verify')->count());
    }

    // 通過的一定是畫面上核對的那支號碼
    public function test_manual_pass_refused_when_number_changed_after_page_opened(): void
    {
        $admin = $this->admin();
        foreach ([null, '+86-13900000001'] as $old) {
            $m = $this->member('中途換號碼的人');
            $m->forceFill(['phone_verified_at' => null, 'phone' => $old, 'phone_pending' => '+86-13800000001'])->save();
            $html = $this->actingAs($admin)->get(route('admin.members.show', $m))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/name="checked_phone" value="\+86-13800000001"/', $html);
            $m->forceFill(['phone_pending' => '+86-13800000002'])->save();

            $this->followingRedirects()->post(route('admin.members.phone-verify', $m), ['note' => '微信核對', 'checked_phone' => '+86-13800000001'])
                ->assertOk()->assertSee('會員換了手機號碼')->assertSee('value="+86-13800000002"', false);
            $f = $m->fresh();
            $this->assertNull($f->phone_verified_at);
            $this->assertSame($old, $f->phone);
            $this->assertSame('+86-13800000002', $f->phone_pending);

            $this->post(route('admin.members.phone-verify', $m), ['note' => '重新核對', 'checked_phone' => '+86-13800000002'])->assertSessionHasNoErrors();
            $this->assertSame('+86-13800000002', $m->fresh()->phone);
            $m->fresh()->forceFill(['phone' => null])->save();
        }
        // 認證過期、沒換號碼：核對的是原本那支；會員改填新的，就不能再用舊的通過
        $m = $this->member('過期的人');
        $m->forceFill(['phone_verified_at' => null, 'phone' => '0911222333', 'phone_pending' => null])->save();
        $this->get(route('admin.members.show', $m))->assertSee('上次認證的，沒有填新的');
        $m->forceFill(['phone_pending' => '0911222444', 'phone_code_hash' => 'x'])->save();
        $this->post(route('admin.members.phone-verify', $m), ['note' => '電話', 'checked_phone' => '0911222333'])->assertSessionHasErrorsIn('phone', ['checked_phone']);
        $this->assertNull($m->fresh()->phone_verified_at);
    }

    // 到期（12 個月）時手動通過的記號一起清掉
    public function test_manual_phone_verification_expires_like_normal(): void
    {
        $m = $this->member('一年前手動通過的人');
        $m->forceFill(['phone' => null, 'phone_verified_at' => now()->subMonths(12)->subDay(), 'phone_manual_at' => now()->subMonths(12)->subDay()])->save();
        $this->artisan('phone:expire')->assertSuccessful();
        $f = $m->fresh();
        $this->assertNull($f->phone_verified_at);
        $this->assertNull($f->phone_manual_at);
    }

    // 後台手機卡片的表格：role 明確寫出來（CSS 改 display 後報讀還認得是表格；小布 2026-12-03）
    public function test_card_tables_carry_explicit_table_roles(): void
    {
        $admin = $this->admin();
        $this->member('列表上的人');
        $html = $this->actingAs($admin)->get('/admin/members')->assertOk()->getContent();
        $this->assertStringContainsString('<table class="news-table table-cards" role="table">', $html);
        $this->assertStringContainsString('<thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">', $html);
        $table = substr($html, strpos($html, 'table-cards" role="table"'));
        $table = substr($table, 0, strpos($table, '</table>'));
        $this->assertSame(substr_count($table, '<td'), substr_count($table, '<td role="cell"'));
        $this->assertSame(substr_count($table, '<tr'), substr_count($table, 'role="row"'));
        $this->assertGreaterThan(0, substr_count($table, 'role="cell" data-label="Email"'));
    }
}
