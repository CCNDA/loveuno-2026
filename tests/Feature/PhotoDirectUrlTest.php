<?php

namespace Tests\Feature;

use App\Models\AlbumPhoto;
use App\Models\Profile;
use App\Models\User;
use App\Support\PhotoStore;
use App\Support\PhotoUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 照片直接給 R2 網址（12/15 會議三-11「送禮物慢」；熊叔叔 12/15 TG 選乙「照片改直接給 R2 網址（減輕主機負擔）」）
class PhotoDirectUrlTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://img.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('avatars');
        config(['loveuno.legacy_photo_url' => self::BASE, 'loveuno.photo_direct' => true]);
        PhotoUrl::$signUsing = static fn (string $key): string => 'https://signed.example.test/' . $key . '?sig=1';
    }

    protected function tearDown(): void
    {
        PhotoUrl::$signUsing = null;
        parent::tearDown();
    }

    private function jpeg(int $w = 900, int $h = 700): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 10, 10, 200, 200, imagecolorallocate($im, 200, 40, 40));
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    private function owner(string $status = 'approved'): User
    {
        $u = User::factory()->create(['name' => '有照片的人']);
        $p = Profile::create(['user_id' => $u->id, 'gender' => '女']);
        $p->forceFill(['photo_path' => 'legacy:member_photo/image/2019/me.jpg', 'photo_status' => $status, 'photo_updated_at' => now()])->save();

        return $u;
    }

    private function viewer(): User
    {
        $v = User::factory()->create();
        Profile::create(['user_id' => $v->id, 'gender' => '男']);

        return $v;
    }

    private function avatarHtml(User $u, User $as): string
    {
        $this->actingAs($as);

        return view('partials.avatar', ['user' => $u->fresh()])->render();
    }

    public function test_avatar_uses_route_until_thumb_is_on_r2_then_signed_url(): void
    {
        Http::fake([self::BASE . '/*' => Http::response($this->jpeg(), 200)]);
        $owner = $this->owner();
        $viewer = $this->viewer();

        // 還沒做縮圖：照舊給站內路由
        $this->assertStringContainsString('src="' . route('photos.show', $owner) . '?v=', $this->avatarHtml($owner, $viewer));

        // 有人看過一次（站內路由做縮圖）→ 回應後推上 R2、寫記號檔
        $this->actingAs($viewer)->get(route('photos.show', $owner) . '?s=t')->assertOk();
        $key = PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true);
        Storage::disk('avatars')->assertExists($key);
        $this->assertTrue(PhotoStore::thumbOnR2($key));

        // 之後頁面直接給 R2 預簽網址
        $this->assertStringContainsString('src="https://signed.example.test/' . $key . '?sig=1"', $this->avatarHtml($owner, $viewer));
    }

    public function test_no_direct_url_for_viewers_who_cannot_see_the_photo(): void
    {
        $owner = $this->owner('pending');
        $viewer = $this->viewer();
        $key = PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true);
        $this->assertTrue(PhotoStore::pushThumbNow($key, $this->jpeg(320, 320)));

        // 待審核的照片：別人拿不到 R2 網址（partial 本來就不放照片；直接問 PhotoUrl 也只給站內路由，路由會 404）
        $this->assertStringNotContainsString('signed.example.test', PhotoUrl::avatar($owner, $viewer));
        $this->assertStringNotContainsString('signed.example.test', PhotoUrl::avatar($owner, null));
        // 本人看得到
        $this->assertStringContainsString('signed.example.test', PhotoUrl::avatar($owner, $owner));

        // 封鎖：照片已經推上 R2，被封鎖的人也拿不到網址
        $owner->profile->forceFill(['photo_status' => 'approved'])->save();
        $this->assertStringContainsString('signed.example.test', PhotoUrl::avatar($owner->fresh(), $viewer));
        \Illuminate\Support\Facades\DB::table('blocks')->insert(['blocker_id' => $owner->id, 'blocked_id' => $viewer->id, 'created_at' => now(), 'updated_at' => now()]);
        request()->attributes->remove('block_ids:' . $viewer->id); // blockRelatedIds 同一個請求內有快取
        $this->assertStringNotContainsString('signed.example.test', PhotoUrl::avatar($owner->fresh(), $viewer->fresh()));
    }

    // 小布 12/19 審查：相簿不是公開內容，原圖（舊站或新版）一律走站內路由，只有縮圖直連
    public function test_album_original_always_uses_route_only_thumb_goes_direct(): void
    {
        $owner = $this->owner();
        $viewer = $this->viewer();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'legacy:member_photo/image/2019/a b.jpg', 'status' => 'approved'])->save();

        // 舊站原圖：不給舊站公開網址
        $this->assertSame(route('album.show', $ph), PhotoUrl::album($ph, $viewer, false));
        // 縮圖還沒推上 R2：站內路由；推上去之後直連
        $this->assertSame(route('album.show', $ph) . '?s=t', PhotoUrl::album($ph, $viewer, true));
        PhotoStore::pushThumbNow(PhotoStore::thumbKey($ph->path, 480, true), 'jpeg');
        $this->assertStringContainsString('signed.example.test', PhotoUrl::album($ph, $viewer, true));
        // 沒登入／被退回：縮圖也走站內路由（路由會擋）
        $this->assertSame(route('album.show', $ph) . '?s=t', PhotoUrl::album($ph, null, true));
        $ph->forceFill(['status' => 'rejected'])->save();
        $this->assertSame(route('album.show', $ph) . '?s=t', PhotoUrl::album($ph->fresh(), $viewer, true));

        // 關掉開關：全部回站內路由
        $ph->forceFill(['status' => 'approved'])->save();
        config(['loveuno.photo_direct' => false]);
        $this->assertSame(route('album.show', $ph) . '?s=t', PhotoUrl::album($ph->fresh(), $viewer, true));
    }

    public function test_diary_original_always_uses_route(): void
    {
        $owner = $this->owner();
        $d = new \App\Models\Diary;
        $d->forceFill(['user_id' => $owner->id, 'title' => 't', 'body' => 'b', 'visibility' => 'public', 'published_on' => now()->toDateString(), 'image_path' => 'diary/x.jpg'])->save();
        $this->assertStringStartsWith(route('diaries.image', $d), PhotoUrl::diary($d, $owner, false));
        $this->assertStringNotContainsString('signed.example.test', PhotoUrl::diary($d, $owner, false));
        PhotoStore::pushThumbNow(PhotoStore::thumbKey('diary/x.jpg', 960, false), 'jpeg');
        $this->assertStringContainsString('signed.example.test', PhotoUrl::diary($d, $owner, true));
    }

    public function test_new_uploads_are_signed_only_when_avatar_disk_is_remote(): void
    {
        $owner = $this->owner();
        $viewer = $this->viewer();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'album/x.jpg', 'status' => 'approved'])->save();
        $tk = PhotoStore::thumbKey('album/x.jpg', 480, true);
        PhotoStore::pushThumbNow($tk, 'jpeg');
        $this->assertSame('https://signed.example.test/' . $tk . '?sig=1', PhotoUrl::album($ph, $viewer, true));

        // 測試站（avatars 是本機磁碟、沒有測試替身）：簽不了，照舊給站內路由，縮圖也不推
        PhotoUrl::$signUsing = null;
        config(['filesystems.disks.avatars.driver' => 'local']);
        $this->assertFalse(PhotoUrl::signable());
        $this->assertSame(route('album.show', $ph) . '?s=t', PhotoUrl::album($ph, $viewer, true));
        PhotoStore::pushThumb('thumbs/aa/x.jpg', 'jpeg', 480, true, 'album/x.jpg');
        $this->assertFalse(PhotoStore::thumbOnR2('thumbs/aa/x.jpg'));
    }

    public function test_deleting_a_photo_removes_its_thumbs_from_r2(): void
    {
        $path = 'album/old.jpg';
        foreach (PhotoStore::THUMB_VARIANTS as [$size, $crop]) {
            $this->assertTrue(PhotoStore::pushThumbNow(PhotoStore::thumbKey($path, $size, $crop), 'jpeg'));
        }
        $other = PhotoStore::thumbKey('album/keep.jpg', 480, true);
        PhotoStore::pushThumbNow($other, 'jpeg');

        PhotoStore::delete($path);

        foreach (PhotoStore::THUMB_VARIANTS as [$size, $crop]) {
            $key = PhotoStore::thumbKey($path, $size, $crop);
            Storage::disk('avatars')->assertMissing($key);
            $this->assertFalse(PhotoStore::thumbOnR2($key));
        }
        Storage::disk('avatars')->assertExists($other);
    }

    // 記號檔不見了（換機、清快取）也要把 R2 上的縮圖刪掉（小布 12/19 審查第 3 點）
    public function test_forget_thumbs_deletes_r2_object_even_without_marker(): void
    {
        $path = 'album/lost-marker.jpg';
        $keys = [];
        foreach (PhotoStore::THUMB_VARIANTS as [$size, $crop]) {
            $k = PhotoStore::thumbKey($path, $size, $crop);
            Storage::disk('avatars')->put($k, 'x'); // 只有 R2 上有，本機沒有記號檔
            $this->assertFalse(PhotoStore::thumbOnR2($k));
            $keys[] = $k;
        }

        PhotoStore::forgetThumbs($path);

        foreach ($keys as $k) {
            Storage::disk('avatars')->assertMissing($k);
        }
    }

    // 註銷帳號：舊站和新版的照片縮圖都從 R2 清掉（小秘 photo-r2 合併審查第 2 點）
    public function test_account_delete_removes_thumbs_for_legacy_and_new_photos(): void
    {
        $u = $this->owner();
        $legacy = 'legacy:member_photo/image/2019/me.jpg';
        $mine = 'album/mine.jpg';
        Storage::disk('avatars')->put($mine, 'x');
        $ph = new AlbumPhoto();
        $ph->forceFill(['user_id' => $u->id, 'path' => $mine, 'status' => 'approved'])->save();
        $keys = [];
        foreach ([$legacy, $mine] as $p) {
            foreach (PhotoStore::THUMB_VARIANTS as [$size, $crop]) {
                $k = PhotoStore::thumbKey($p, $size, $crop);
                $this->assertTrue(PhotoStore::pushThumbNow($k, 'jpeg'));
                $keys[] = $k;
            }
        }
        $other = PhotoStore::thumbKey('album/keep.jpg', 480, true);
        PhotoStore::pushThumbNow($other, 'jpeg');

        $this->assertTrue(\App\Support\AccountDeleter::delete($u, '測試註銷', $u));

        foreach ($keys as $k) {
            Storage::disk('avatars')->assertMissing($k);
            $this->assertFalse(PhotoStore::thumbOnR2($k));
        }
        Storage::disk('avatars')->assertExists($other);
        Storage::disk('avatars')->assertMissing($mine);
    }

    public function test_push_command_backfills_local_thumbs_once(): void
    {
        $owner = $this->owner(); // 原圖要還在資料表裡（大頭照 legacy:member_photo/image/2019/me.jpg）才推
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'album/a.jpg', 'status' => 'approved'])->save();
        $avatarKey = PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true);
        $albumKey = PhotoStore::thumbKey('album/a.jpg', 480, true);
        Storage::disk('local')->put($avatarKey, $this->jpeg(320, 320));
        Storage::disk('local')->put($albumKey, $this->jpeg(480, 480));
        Storage::disk('local')->put('thumbs/.big.lock', '');

        $this->artisan('thumbs:push-r2')->expectsOutputToContain('推 2 張、失敗 0 張、之前推過 0 張')->assertExitCode(0);
        Storage::disk('avatars')->assertExists($avatarKey);
        Storage::disk('avatars')->assertExists($albumKey);
        $this->assertTrue(PhotoStore::thumbOnR2($avatarKey));

        $this->artisan('thumbs:push-r2')->expectsOutputToContain('推 0 張、失敗 0 張、之前推過 2 張')->assertExitCode(0);
    }

    // 小布 PR #18 審查第 5 點：原圖已刪（換照片、刪相簿、會員註銷清資料）留下的本機縮圖不推 R2、本機那張刪掉；
    // 之前已經推上去的孤兒只列出來，不刪 R2
    public function test_push_command_skips_orphans_and_lists_pushed_orphans_without_deleting(): void
    {
        $owner = $this->owner();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'album/live.jpg', 'status' => 'approved'])->save();
        $d = new \App\Models\Diary;
        $d->forceFill(['user_id' => $owner->id, 'title' => 't', 'body' => 'b', 'visibility' => 'public', 'published_on' => now()->toDateString(), 'image_path' => 'diary/live.jpg'])->save();

        $live = [
            PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true),
            PhotoStore::thumbKey('album/live.jpg', 480, true),
            PhotoStore::thumbKey('diary/live.jpg', 960, false),
        ];
        $orphan = PhotoStore::thumbKey('album/deleted.jpg', 480, true);       // 相簿照片已刪
        $pushedOrphan = PhotoStore::thumbKey('photo/old-avatar.jpg', 320, true); // 換掉的舊大頭照：之前推過
        $local = Storage::disk('local');
        foreach ([...$live, $orphan] as $k) {
            $local->put($k, $this->jpeg(320, 320));
        }
        touch($local->path($orphan), time() - 600);
        $local->put(substr($pushedOrphan, 0, -4) . '.r2', '');
        Storage::disk('avatars')->put($pushedOrphan, 'old');

        $this->artisan('thumbs:push-r2')
            ->expectsOutputToContain('推 3 張、失敗 0 張、之前推過 0 張；原圖已刪不推 1 張')
            ->expectsOutputToContain('R2 上原圖已刪的舊縮圖 1 張（只列不刪')
            ->assertExitCode(0);
        foreach ($live as $k) {
            Storage::disk('avatars')->assertExists($k);
        }
        Storage::disk('avatars')->assertMissing($orphan);
        $local->assertMissing($orphan);
        Storage::disk('avatars')->assertExists($pushedOrphan); // 只列不刪
        $this->assertTrue(PhotoStore::thumbOnR2($pushedOrphan));

        $this->artisan('thumbs:push-r2', ['--list-orphans' => true])
            ->expectsOutputToContain('推 0 張、失敗 0 張、之前推過 3 張；原圖已刪不推 0 張')
            ->expectsOutput($pushedOrphan)
            ->assertExitCode(0);
        Storage::disk('avatars')->assertExists($pushedOrphan);
    }

    // 剛做好的縮圖（名單算好以後才上傳的新照片）不刪本機那張，只是這一輪不推
    public function test_push_command_keeps_fresh_local_thumb_not_in_list(): void
    {
        $fresh = PhotoStore::thumbKey('album/just-uploaded.jpg', 480, true);
        Storage::disk('local')->put($fresh, $this->jpeg(480, 480));
        touch(Storage::disk('local')->path($fresh), time() + 60);

        $this->artisan('thumbs:push-r2')->expectsOutputToContain('原圖已刪不推 1 張')->assertExitCode(0);
        Storage::disk('local')->assertExists($fresh);
        Storage::disk('avatars')->assertMissing($fresh);
    }

    public function test_live_thumb_keys_cover_every_photo_column(): void
    {
        $owner = $this->owner();
        $owner->profile->forceFill(['cover_path' => 'cover/c.jpg'])->save();
        $story = new \App\Models\LoveStory;
        $story->forceFill(['submitter_id' => $owner->id, 'title' => '見證', 'body' => '內容', 'photo_path' => 'story/s.jpg', 'status' => 'approved'])->save();
        $keys = PhotoStore::liveThumbKeys();
        foreach (['legacy:member_photo/image/2019/me.jpg', 'cover/c.jpg', 'story/s.jpg'] as $path) {
            foreach (PhotoStore::THUMB_VARIANTS as [$size, $crop]) {
                $this->assertTrue(PhotoStore::isLiveThumb($keys, PhotoStore::thumbKey($path, $size, $crop)), $path);
            }
        }
        $this->assertFalse(PhotoStore::isLiveThumb($keys, PhotoStore::thumbKey('album/none.jpg', 480, true)));
        $this->assertFalse(PhotoStore::isLiveThumb($keys, 'thumbs/zz/not-a-hash.jpg'));
    }

    // 小布 12/24 審查：算完名單以後、推上 R2 之前照片被刪（PhotoStore::delete 先刪了 R2），推完要收回，不能留在 R2
    public function test_push_command_recalls_thumb_whose_photo_was_deleted_mid_run(): void
    {
        $owner = $this->owner();
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'album/racy.jpg', 'status' => 'approved'])->save();
        $racy = PhotoStore::thumbKey('album/racy.jpg', 480, true);
        $avatar = PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true);
        Storage::disk('local')->put($racy, $this->jpeg(480, 480));
        Storage::disk('local')->put($avatar, $this->jpeg(320, 320));

        // 推第一張的時候會員剛好刪掉這張相簿照片（照 AlbumController::destroy 的做法：刪 R2 縮圖、刪資料列）
        $fake = Storage::disk('avatars');
        $deleted = false;
        $wrapped = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends \Illuminate\Filesystem\FilesystemAdapter {
            public ?\Closure $before = null;

            public function put($path, $contents, $options = [])
            {
                if ($this->before) {
                    ($this->before)($path);
                }

                return parent::put($path, $contents, $options);
            }
        };
        $wrapped->before = function (string $path) use ($ph, $racy, &$deleted): void {
            if (! $deleted && $path === $racy) {
                $deleted = true;
                PhotoStore::delete($ph->path, 'album', (int) $ph->user_id);
                $ph->delete();
            }
        };
        Storage::set('avatars', $wrapped);

        $this->artisan('thumbs:push-r2')->expectsOutputToContain('已收回 1 張')->assertExitCode(0);
        $this->assertTrue($deleted);
        Storage::disk('avatars')->assertMissing($racy);
        $this->assertFalse(PhotoStore::thumbOnR2($racy));
        Storage::disk('avatars')->assertExists($avatar);
        $this->assertTrue(PhotoStore::thumbOnR2($avatar));
    }

    public function test_push_command_skips_empty_local_thumb(): void
    {
        $this->owner();
        $avatar = PhotoStore::thumbKey('legacy:member_photo/image/2019/me.jpg', 320, true);
        Storage::disk('local')->put($avatar, '');

        $this->artisan('thumbs:push-r2')->expectsOutputToContain('推 0 張、失敗 0 張、之前推過 0 張；原圖已刪不推 0 張。讀不到或空檔跳過 1 張')->assertExitCode(0);
        Storage::disk('avatars')->assertMissing($avatar);
        $this->assertFalse(PhotoStore::thumbOnR2($avatar));
    }

    public function test_forget_thumbs_also_deletes_local_copy(): void
    {
        $key = PhotoStore::thumbKey('album/gone.jpg', 480, true);
        Storage::disk('local')->put($key, 'x');
        Storage::disk('avatars')->put($key, 'x');
        PhotoStore::forgetThumbs('album/gone.jpg');
        Storage::disk('local')->assertMissing($key);
        Storage::disk('avatars')->assertMissing($key);
    }

    public function test_public_love_story_photo_on_home_page_for_guests(): void
    {
        $owner = $this->owner();
        $story = new \App\Models\LoveStory;
        $story->forceFill(['submitter_id' => $owner->id, 'title' => '見證', 'body' => '內容', 'photo_path' => 'legacy:member_photo/testi_pic/s.jpg', 'status' => 'approved'])->save();
        $this->assertSame(self::BASE . '/member_photo/testi_pic/s.jpg', PhotoUrl::story($story, null));
        $story->forceFill(['status' => 'pending'])->save();
        $this->assertSame(route('love-stories.photo', $story), PhotoUrl::story($story->fresh(), null));
        // 審核中的見證：投稿人、管理者看得到，但不直連（舊站網址撤不回來）
        $this->assertSame(route('love-stories.photo', $story), PhotoUrl::story($story->fresh(), $owner));
    }
}
