<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use App\Support\PhotoStore;
use App\Support\PhotoUrl;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 新照片存不進去時，舊照片、日記都不動，會員看得到原因；做縮圖途中照片被刪掉，不留縮圖
class PhotoStoreSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('avatars');
        config(['loveuno.legacy_photo_url' => 'https://img.example.test', 'loveuno.photo_direct' => true]);
        PhotoUrl::$signUsing = static fn (string $key): string => 'https://signed.example.test/' . $key;
    }

    protected function tearDown(): void
    {
        PhotoUrl::$signUsing = null;
        parent::tearDown();
    }

    // 換成「讀、寫之前先做一件事」的磁碟，用來模擬存不進去、或剛好有人刪照片
    private function hookDisk(?\Closure $onGet, ?\Closure $onPut, ?\Closure $onDelete = null): void
    {
        $d = Storage::disk('avatars');
        Storage::set('avatars', new class($d->getDriver(), $d->getAdapter(), $d->getConfig(), $onGet, $onPut, $onDelete) extends FilesystemAdapter
        {
            public function __construct($driver, $adapter, array $config, public ?\Closure $onGet, public ?\Closure $onPut, public ?\Closure $onDelete)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function get($path)
            {
                $bytes = parent::get($path);
                $this->onGet && ($this->onGet)($path);

                return $bytes;
            }

            public function put($path, $contents, $options = [])
            {
                if ($this->onPut && ($this->onPut)($path) === false) {
                    return false;
                }

                return parent::put($path, $contents, $options);
            }

            public function delete($paths)
            {
                if ($this->onDelete && ($this->onDelete)($paths) === false) {
                    return false;
                }

                return parent::delete($paths);
            }
        });
    }

    private function jpeg(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(900, 700));

        return (string) ob_get_clean();
    }

    private function member(?string $photo = null): User
    {
        $u = User::factory()->create();
        $p = Profile::create(['user_id' => $u->id, 'gender' => '女']);
        $p->forceFill(['photo_path' => $photo, 'photo_status' => $photo ? 'approved' : ''])->save();

        return $u->fresh();
    }

    private function fails(): array
    {
        return ['丟例外' => fn () => throw new \RuntimeException('disk full'), '回 false' => fn () => false];
    }

    public function test_avatar_kept_and_member_told_when_new_photo_cannot_be_saved(): void
    {
        Storage::disk('avatars')->put('old.jpg', $this->jpeg());
        $u = $this->member('old.jpg');
        foreach ($this->fails() as $why => $f) {
            $this->hookDisk(null, $f);
            $this->actingAs($u)->from('/me/photo')->post('/me/photo', ['photo' => UploadedFile::fake()->image('a.jpg', 500, 500)])
                ->assertRedirect()->assertSessionHasErrors(['photo' => '照片沒有存好，原本的照片沒有變。請過一會兒再試一次。'], null, 'photo');
            $p = $u->profile->fresh();
            $this->assertSame(['old.jpg', 'approved', null, ''], [$p->photo_path, $p->photo_status, $p->photo_review_path, $p->photo_review_status], $why);
            Storage::disk('avatars')->assertExists('old.jpg');
        }
        $this->hookDisk(null, null); // 恢復正常就存得進去
        $this->actingAs($u)->post('/me/photo', ['photo' => UploadedFile::fake()->image('a.jpg', 500, 500)])->assertSessionHasNoErrors();
        Storage::disk('avatars')->assertExists([$u->profile->fresh()->photo_review_path, 'old.jpg']);
    }

    // 退回、收回、換照時檔案刪不掉（丟例外、或只回 false）：頁面照常、資料不再指向它、檔案還在，而且查得到是哪個檔、從哪裡刪的
    public function test_undeletable_photo_is_logged_and_page_still_works(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            if (str_contains($e->message, '照片檔刪不掉')) {
                $logged[] = $e->context;
            }
        });
        $upload = fn (User $u) => $this->actingAs($u)->post('/me/photo', ['photo' => UploadedFile::fake()->image('n.jpg', 500, 500)]);
        $decide = fn (User $u, string $d) => $this->actingAs($admin)->post(route('admin.photos.decide', $u->profile), ['decision' => $d, 'photo' => 'wait.jpg', 'reason' => $d === 'reject' ? Profile::PHOTO_REJECT_REASONS[0] : null]);
        // 做什麼 => [怎麼做, 哪個檔刪不掉, 紀錄寫從哪裡刪的, 之後的 photo_path, 之後的送審狀態]
        $flows = [
            '退回' => [fn (User $u) => $decide($u, 'reject'), 'wait.jpg', 'admin_photo_reject', 'old.jpg', 'rejected'],
            '收回' => [fn (User $u) => $this->actingAs($u)->delete('/me/photo/review'), 'wait.jpg', 'photo_cancel', 'old.jpg', ''],
            '送審中再換一張' => [$upload, 'wait.jpg', 'photo_replace', 'old.jpg', 'pending'],
            '通過、換掉舊的' => [fn (User $u) => $decide($u, 'approve'), 'old.jpg', 'photo_replace', 'wait.jpg', ''],
            '刪掉現在那張' => [fn (User $u) => $this->actingAs($u)->delete('/me/photo'), 'old.jpg', 'photo_delete', null, 'pending'],
        ];
        foreach ($flows as $name => [$do, $stuck, $source, $photo, $review]) {
            foreach ($this->fails() + ['刪得掉' => null] as $why => $f) {
                $this->hookDisk(null, null);
                Storage::disk('avatars')->put('old.jpg', $this->jpeg());
                Storage::disk('avatars')->put('wait.jpg', $this->jpeg());
                $u = $this->member('old.jpg');
                $u->profile->forceFill(['photo_review_path' => 'wait.jpg', 'photo_review_status' => 'pending', 'photo_review_at' => now()])->save();
                $this->hookDisk(null, null, $f);
                $logged = [];
                $do($u->fresh())->assertRedirect()->assertSessionHasNoErrors();
                $this->hookDisk(null, null);
                $p = $u->profile->fresh();
                $this->assertSame([$photo, $review], [$p->photo_path, $p->photo_review_status], "{$name}｜{$why}");
                $this->assertNotContains($stuck, [$p->photo_path, $p->photo_review_path], "{$name}｜{$why}");
                if ($f === null) {
                    Storage::disk('avatars')->assertMissing($stuck);
                    $this->assertSame([], $logged, "{$name}｜{$why}");

                    continue;
                }
                Storage::disk('avatars')->assertExists($stuck);
                $this->assertSame([['avatars', $stuck, $source, $u->id]], array_map(fn ($c) => [$c['disk'], $c['path'], $c['source'], $c['owner']], $logged), "{$name}｜{$why}");
            }
        }
    }

    // 連 log 都寫不進去，頁面也要照常
    public function test_page_still_works_when_log_is_not_writable_either(): void
    {
        Storage::disk('avatars')->put('wait.jpg', $this->jpeg());
        $u = $this->member();
        $u->profile->forceFill(['photo_review_path' => 'wait.jpg', 'photo_review_status' => 'pending', 'photo_review_at' => now()])->save();
        $this->hookDisk(null, null, fn () => false);
        Log::shouldReceive('error')->andThrow(new \UnexpectedValueException('log'));
        $to = ini_set('error_log', $file = tempnam(sys_get_temp_dir(), 'lu'));
        $this->actingAs($u)->delete('/me/photo/review')->assertRedirect()->assertSessionHasNoErrors();
        ini_set('error_log', (string) $to);
        $this->assertStringContainsString('wait.jpg（photo_cancel，會員 ' . $u->id, (string) file_get_contents($file));
        unlink($file);
        $this->assertNull($u->profile->fresh()->photo_review_path);
    }

    public function test_diary_not_published_or_changed_when_photo_cannot_be_saved(): void
    {
        Storage::disk('avatars')->put('d.jpg', $this->jpeg());
        $u = $this->member();
        $d = $u->diaries()->create(['title' => '原本', 'body' => '原本的內容', 'visibility' => 'public', 'is_prayer' => false, 'published_on' => now()->toDateString()]);
        $d->forceFill(['image_path' => 'd.jpg', 'image_status' => 'approved'])->save();
        $form = ['title' => '新的', 'body' => '新的內容', 'visibility' => 'public', 'image' => UploadedFile::fake()->image('b.jpg', 600, 400)];
        $msg = ['image' => '照片沒有存好，日記也先不存。請過一會兒再試一次。'];
        foreach ($this->fails() as $why => $f) {
            $this->hookDisk(null, $f);
            $this->actingAs($u)->post(route('diaries.store'), $form)->assertSessionHasErrors($msg)->assertSessionHasInput('body', '新的內容');
            $this->actingAs($u)->put(route('diaries.update', $d), $form)->assertSessionHasErrors($msg);
            $this->assertSame(1, Diary::count(), $why);
            $this->assertSame(['原本', 'd.jpg'], [$d->fresh()->title, $d->fresh()->image_path], $why);
            Storage::disk('avatars')->assertExists('d.jpg');
        }
        $this->hookDisk(null, null);
        $this->actingAs($u)->post(route('diaries.store'), $form)->assertSessionHasNoErrors();
        $this->assertSame(2, Diary::count());
        Storage::disk('avatars')->assertExists(Diary::latest('id')->first()->image_path);
    }

    private function assertNoThumbs(string $path, string $why): void
    {
        $key = PhotoStore::thumbKey($path, 320, true);
        Storage::disk('avatars')->assertMissing($key);
        Storage::disk('local')->assertMissing([$key, substr($key, 0, -4) . '.r2']);
        $this->assertFalse(PhotoStore::thumbOnR2($key), $why);
    }

    private function runDeferred(): void
    {
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
    }

    public function test_thumb_removed_when_photo_deleted_while_making_or_pushing_it(): void
    {
        // 做縮圖、推縮圖，各在途中刪一次
        foreach (['做縮圖' => true, '推縮圖' => false] as $why => $onGet) {
            Storage::disk('avatars')->put('p.jpg', $this->jpeg());
            $once = function (string $path) use (&$done, $onGet): void {
                if (! $done && ($onGet ? $path === 'p.jpg' : str_starts_with($path, 'thumbs/'))) {
                    $done = true;
                    PhotoStore::delete('p.jpg');
                }
            };
            $done = false;
            $this->hookDisk($onGet ? $once : null, $onGet ? null : $once);
            $this->assertNotNull(PhotoStore::thumb('p.jpg'), $why);
            $this->runDeferred();
            $this->assertTrue($done, $why);
            $this->assertNoThumbs('p.jpg', $why);
            $this->hookDisk(null, null);
        }
    }

    // 本機存照片的站（不推 R2）：做縮圖途中被刪，一樣不留
    public function test_thumb_removed_when_photo_deleted_and_thumbs_are_not_pushed(): void
    {
        PhotoUrl::$signUsing = null;
        config(['filesystems.disks.avatars.driver' => 'local']);
        $this->assertFalse(PhotoUrl::signable());
        Storage::disk('avatars')->put('p.jpg', $this->jpeg());
        $this->hookDisk(fn ($path) => $path === 'p.jpg' && PhotoStore::delete('p.jpg'), null);
        $this->assertNotNull(PhotoStore::thumb('p.jpg'));
        Storage::disk('local')->assertMissing(PhotoStore::thumbKey('p.jpg', 320, true));
    }

    // 同一張舊站照片有「不再用」的紀錄，但還有別的地方在用：縮圖要留著
    public function test_legacy_thumb_kept_when_still_used_elsewhere(): void
    {
        $path = 'legacy:member_photo/image/2019/two.jpg';
        $this->member($path);
        PhotoStore::recordLegacyRemoval($path, 'album');
        $this->assertDatabaseHas('legacy_photo_removals', ['path' => $path]);
        Http::fake(['*' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);
        PhotoStore::thumb($path);
        $this->runDeferred();
        $this->assertTrue(PhotoStore::thumbOnR2(PhotoStore::thumbKey($path, 320, true)));
    }

    public function test_legacy_thumb_removed_when_nobody_uses_the_photo_any_more_and_kept_otherwise(): void
    {
        $path = 'legacy:member_photo/image/2019/me.jpg';
        $u = $this->member($path);
        $key = PhotoStore::thumbKey($path, 320, true);
        $remove = false;
        Http::fake(function () use (&$remove, $u, $path) {
            if ($remove) {
                $u->profile->forceFill(['photo_path' => null])->save();
                PhotoStore::delete($path);
            }

            return Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']);
        });
        PhotoStore::thumb($path);
        $this->runDeferred();
        Storage::disk('avatars')->assertExists($key); // 對照：還在用的縮圖要留著
        Storage::disk('local')->assertExists($key);
        $this->assertTrue(PhotoStore::thumbOnR2($key));

        PhotoStore::forgetThumbs($path);
        $remove = true;
        PhotoStore::thumb($path);
        $this->runDeferred();
        $this->assertNoThumbs($path, '舊站照片');
    }

    public function test_normal_new_photo_thumb_is_kept(): void
    {
        Storage::disk('avatars')->put('p.jpg', $this->jpeg());
        PhotoStore::thumb('p.jpg');
        $this->runDeferred();
        $key = PhotoStore::thumbKey('p.jpg', 320, true);
        Storage::disk('avatars')->assertExists($key);
        Storage::disk('local')->assertExists($key);
    }
}
