<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use App\Support\AccountDeleter;
use App\Support\BetaChangeRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 公測站：帳號在新版註銷之後，15 分鐘一次的舊→新同步（legacy:import-content）不可以把那個人的日記再搬回來。
// 2026-12-03 小芯（Asana 1220690700083353）：接「代為註銷」到最新版時讀同步程式想到的——
// 同步用 users.legacy_id 對人，註銷的帳號 legacy_id 還在；AccountDeleter 是整批刪日記，不會留下「會員在新版刪掉」的紀錄。
class DeletedAccountSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.beta_audit' => true]);
        BetaChangeRecorder::$importing = false;
        Notification::fake();
        $this->dir = sys_get_temp_dir() . '/lu-delsync-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function member(int $lid): User
    {
        $u = User::factory()->create(['legacy_id' => $lid]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'marital' => '未婚']);

        return $u;
    }

    private function export(array $diaries, ?array $owners): void
    {
        file_put_contents("{$this->dir}/content_manifest.json", json_encode(['since' => $owners === null ? null : '2026-11-21 00:00:00',
            'diary_owners' => $owners, 'kinds' => ['diary'], 'counts' => []]));
        file_put_contents("{$this->dir}/diary.jsonl", implode('', array_map(fn ($d) => json_encode($d + ['date' => '2026-11-01', 'status' => 0], JSON_UNESCAPED_UNICODE) . "\n", $diaries)));
    }

    private function sync(): void
    {
        $this->artisan('legacy:import-content', ['dir' => $this->dir, '--update-from-legacy' => true])->assertSuccessful();
    }

    public function test_diaries_of_a_deleted_account_do_not_come_back_on_next_sync(): void
    {
        $u = $this->member(1000807);
        $other = $this->member(1000808);
        $rows = [
            ['legacy_id' => 71, 'owner' => 1000807, 'title' => '我的日記', 'body' => '有個人資料的內容'],
            ['legacy_id' => 72, 'owner' => 1000808, 'title' => '別人的日記', 'body' => '別人的內容'],
        ];
        $this->export($rows, [1000807, 1000808]);
        $this->sync();
        $this->assertSame(1, Diary::where('user_id', $u->id)->count(), '前提：同步先把日記搬進來');

        // 自己註銷
        $this->assertTrue(AccountDeleter::delete($u, '不想用了', $u));
        $this->assertSame(0, Diary::where('user_id', $u->id)->count());

        // 舊站那邊帳號和日記都還在，下一輪同步照樣送來
        $this->export($rows, [1000807, 1000808]);
        $this->sync();
        $this->assertSame(0, Diary::where('user_id', $u->id)->count(), '註銷的帳號，日記不可以被同步搬回來');
        $this->assertSame(1, Diary::where('user_id', $other->id)->count(), '別人的不受影響');
    }

    public function test_admin_page_reminds_to_delete_in_legacy_site_too(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $synced = $this->member(1000810);
        $native = User::factory()->create();
        Profile::create(['user_id' => $native->id, 'gender' => '男', 'birth_year' => 1988, 'marital' => '未婚']);
        $this->actingAs($admin)->get(route('admin.members.show', $synced))->assertOk()->assertSee('舊站的帳號還在')->assertSee('停用／停權');
        $this->actingAs($admin)->get(route('admin.members.show', $native))->assertOk()->assertDontSee('舊站的帳號還在');
        config(['loveuno.beta_audit' => false]); // 正式開放後不再同步，就不用提醒
        $this->actingAs($admin)->get(route('admin.members.show', $synced))->assertOk()->assertDontSee('舊站的帳號還在');
    }

    public function test_same_when_an_admin_deletes_the_account(): void
    {
        $u = $this->member(1000809);
        $admin = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $rows = [['legacy_id' => 81, 'owner' => 1000809, 'title' => '我的日記', 'body' => '內容']];
        $this->export($rows, [1000809]);
        $this->sync();
        $this->assertSame(1, Diary::where('user_id', $u->id)->count());

        $this->actingAs($admin);
        $this->assertTrue(AccountDeleter::delete($u, '本人來電要求', $admin));
        auth()->logout();

        $this->export($rows, [1000809]);
        $this->sync();
        $this->assertSame(0, Diary::where('user_id', $u->id)->count(), '代為註銷的帳號，日記不可以被同步搬回來');
    }
}
