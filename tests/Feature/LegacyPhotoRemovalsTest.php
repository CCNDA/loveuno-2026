<?php

namespace Tests\Feature;

use App\Models\AlbumPhoto;
use App\Models\Profile;
use App\Models\User;
use App\Support\AccountDeleter;
use App\Support\BetaChangeRecorder;
use App\Support\PhotoStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 新版刪掉／退件的舊站照片（legacy:）要記到 legacy_photo_removals，切換後照表刪 R2 原檔（Asana 1220767329191271，小布 11/22 複審第 2 項）
class LegacyPhotoRemovalsTest extends TestCase
{
    use RefreshDatabase;

    private const LP = 'legacy:member_photo/image/2019/me.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        BetaChangeRecorder::$importing = false;
        Storage::fake('avatars');
        Notification::fake();
    }

    private function member(bool $admin = false): User
    {
        $u = User::factory()->create();
        if ($admin) {
            $u->forceFill(['is_admin' => true])->save();
        }
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    private function rows(): array
    {
        return DB::table('legacy_photo_removals')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_album_delete_of_legacy_photo_is_recorded(): void
    {
        $me = $this->member();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $me->id, 'path' => self::LP, 'status' => 'approved'])->save();

        $this->actingAs($me)->delete("/me/album/{$ph->id}")->assertRedirect();

        $this->assertSame(0, AlbumPhoto::count());
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(self::LP, $rows[0]['path']);
        $this->assertSame('album', $rows[0]['source']);
        $this->assertSame($me->id, (int) $rows[0]['owner_id']);
        $this->assertSame('user:' . $me->id, $rows[0]['actor']);
        $this->assertNull($rows[0]['purged_at']);
    }

    public function test_new_site_files_are_deleted_and_not_recorded(): void
    {
        $me = $this->member();
        Storage::disk('avatars')->put('abc.jpg', 'x');
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $me->id, 'path' => 'abc.jpg', 'status' => 'approved'])->save();

        $this->actingAs($me)->delete("/me/album/{$ph->id}")->assertRedirect();

        Storage::disk('avatars')->assertMissing('abc.jpg');
        $this->assertCount(0, $this->rows());
    }

    public function test_admin_reject_of_legacy_avatar_is_recorded(): void
    {
        $admin = $this->member(true);
        $u = $this->member();
        Profile::whereKey($u->id)->update(['photo_review_path' => self::LP, 'photo_review_status' => 'pending']);

        $this->actingAs($admin)->post("/admin/photos/{$u->id}", ['decision' => 'reject', 'photo' => self::LP, 'reason' => '不是本人的照片'])->assertRedirect();

        $this->assertNull(Profile::find($u->id)->photo_review_path);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('admin_photo_reject', $rows[0]['source']);
        $this->assertSame($u->id, (int) $rows[0]['owner_id']);
        $this->assertSame('user:' . $admin->id, $rows[0]['actor']);
    }

    public function test_account_delete_records_every_legacy_file(): void
    {
        $u = $this->member();
        Profile::whereKey($u->id)->update(['photo_path' => self::LP, 'photo_status' => 'approved', 'cover_path' => 'new-cover.jpg']);
        Storage::disk('avatars')->put('new-cover.jpg', 'x');
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $u->id, 'path' => 'legacy:member_photo/image/2019/album.jpg', 'status' => 'approved'])->save();

        $this->assertTrue(AccountDeleter::delete($u, '測試', $u));

        $paths = array_column($this->rows(), 'path');
        sort($paths);
        $this->assertSame(['legacy:member_photo/image/2019/album.jpg', self::LP], $paths);
        $this->assertSame(['account_delete'], array_values(array_unique(array_column($this->rows(), 'source'))));
        Storage::disk('avatars')->assertMissing('new-cover.jpg');
    }

    public function test_recording_failure_does_not_block_delete(): void
    {
        $me = $this->member();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $me->id, 'path' => self::LP, 'status' => 'approved'])->save();
        Schema::drop('legacy_photo_removals');

        $this->actingAs($me)->delete("/me/album/{$ph->id}")->assertRedirect();

        $this->assertSame(0, AlbumPhoto::count());
    }

    public function test_backfill_from_beta_audits_is_idempotent(): void
    {
        $now = now()->subDays(3);
        DB::table('beta_audits')->insert([
            // 刪掉的相簿照片：要回補
            ['actor' => 'user:7', 'table_name' => 'album_photos', 'record_id' => '1', 'action' => 'deleted',
                'before' => json_encode(['user_id' => 7, 'path' => 'legacy:member_photo/image/a.jpg']), 'after' => null, 'created_at' => $now],
            // 大頭照換掉：舊的 legacy 不見了，要回補
            ['actor' => 'user:8', 'table_name' => 'profiles', 'record_id' => '8', 'action' => 'updated',
                'before' => json_encode(['photo_path' => 'legacy:member_photo/image/b.jpg']), 'after' => json_encode(['photo_path' => 'x.jpg']), 'created_at' => $now],
            // 只改別的欄位，legacy 照片還在：不補
            ['actor' => 'user:9', 'table_name' => 'profiles', 'record_id' => '9', 'action' => 'updated',
                'before' => json_encode(['photo_path' => 'legacy:member_photo/image/c.jpg', 'intro' => 'a']), 'after' => json_encode(['photo_path' => 'legacy:member_photo/image/c.jpg', 'intro' => 'b']), 'created_at' => $now],
        ]);

        $this->artisan('legacy-photos:backfill-removals', ['--dry-run' => true])->assertSuccessful();
        $this->assertCount(0, $this->rows());

        $this->artisan('legacy-photos:backfill-removals')->assertSuccessful();
        $rows = $this->rows();
        $this->assertSame(['legacy:member_photo/image/a.jpg', 'legacy:member_photo/image/b.jpg'], array_column($rows, 'path'));
        $this->assertSame(['backfill:album_photos', 'backfill:profiles'], array_column($rows, 'source'));
        $this->assertSame([7, 8], array_map('intval', array_column($rows, 'owner_id')));

        $this->artisan('legacy-photos:backfill-removals')->assertSuccessful();
        $this->assertCount(2, $this->rows());
    }

    public function test_photostore_delete_ignores_empty(): void
    {
        PhotoStore::delete(null, 'x');
        PhotoStore::delete('', 'x');
        PhotoStore::recordLegacyRemoval('not-legacy.jpg', 'x');
        $this->assertCount(0, $this->rows());
    }
}
