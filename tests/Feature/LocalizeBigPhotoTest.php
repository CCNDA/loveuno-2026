<?php

namespace Tests\Feature;

use App\Models\AlbumPhoto;
use App\Models\Profile;
use App\Models\User;
use App\Support\BetaChangeRecorder;
use App\Support\PhotoStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 舊站搬來的超大照片換成新站自己的縮小檔（熊叔叔 2026-12-03 選丙；Asana 1220767466375779）
// 重點：換了以後舊站同步不能把路徑蓋回去（原本會，還會刪掉新檔）；會員在舊站真的換照片時照舊覆蓋；可以還原。
class LocalizeBigPhotoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://r2.example.test';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        BetaChangeRecorder::$importing = false;
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Storage::fake('avatars');
        Storage::fake('local');
        $this->dir = sys_get_temp_dir() . '/lu-lg-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function jpeg(int $w, int $h, string $name): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 120, 60));
        $path = "{$this->dir}/{$name}";
        imagejpeg($im, $path, 90);

        return $path;
    }

    private function member(int $lid, ?string $photo = null): User
    {
        $u = User::factory()->create(['legacy_id' => $lid]);
        $p = Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        if ($photo) {
            $p->forceFill(['photo_path' => $photo, 'photo_status' => 'approved', 'photo_updated_at' => now()->subDay()])->save();
        }

        return $u;
    }

    private function export(int $lid, string $photo): void
    {
        file_put_contents("{$this->dir}/export.json", json_encode(['members' => [[
            'legacy_id' => $lid, 'status' => 2, 'email' => "m{$lid}@example.com", 'password_hash' => password_hash('x', PASSWORD_BCRYPT),
            'nickname' => '舊站會員', 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市', 'church' => '', 'church_visible' => false,
            'job' => '', 'intro' => '', 'photo' => $photo, 'photo_approved' => true,
        ]]], JSON_UNESCAPED_UNICODE));
    }

    // 舊站那張還在等審（photo_review_*）：縮小、還原、再匯入都要認得
    public function test_waiting_photo_can_be_shrunk_and_import_does_not_put_the_big_one_back(): void
    {
        $big = 'legacy:member_photo/image/big.jpg';
        $u = $this->member(1000777);
        $u->profile->forceFill(['photo_review_path' => $big, 'photo_review_status' => 'pending', 'photo_review_at' => now()->subDay()])->save();
        $small = $this->jpeg(900, 900, 'small.jpg');
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $small])->assertSuccessful();
        $lg = PhotoStore::localizedName($big);
        $this->assertSame([$lg, 'pending', null], array_values($u->profile->fresh()->only(['photo_review_path', 'photo_review_status', 'photo_path'])));

        $this->export(1000777, $big);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--refresh' => true])->assertSuccessful();
        $this->assertSame([$lg, null], array_values($u->profile->fresh()->only(['photo_review_path', 'photo_path'])));
        Storage::disk('avatars')->assertExists($lg);

        // 舊站換了一張、也審過了：直接換上去，原本等審的那張拿掉（不然之後按通過會換回舊的）
        $this->export(1000777, 'legacy:member_photo/image/new.jpg');
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--refresh' => true])->assertSuccessful();
        $this->assertSame(['legacy:member_photo/image/new.jpg', 'approved', null, ''], array_values($u->profile->fresh()->only(['photo_path', 'photo_status', 'photo_review_path', 'photo_review_status'])));
        Storage::disk('avatars')->assertMissing($lg);
    }

    public function test_waiting_photo_can_be_reverted_and_members_own_upload_is_kept(): void
    {
        $big = 'legacy:member_photo/image/big.jpg';
        $u = $this->member(1000778);
        $u->profile->forceFill(['photo_review_path' => $big, 'photo_review_status' => 'pending'])->save();
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $this->jpeg(900, 900, 's.jpg')])->assertSuccessful();
        $this->artisan('photos:localize-big', ['action' => 'revert', 'a' => 'avatar', 'b' => $u->id])->assertSuccessful();
        $this->assertSame($big, $u->profile->fresh()->photo_review_path);

        // 會員自己在新站送審的那張，匯入不動它
        $own = str_repeat('a', 40) . '.jpg';
        Storage::disk('avatars')->put($own, 'x');
        $u->profile->fresh()->forceFill(['photo_review_path' => $own, 'photo_review_status' => 'pending'])->save();
        $this->export(1000778, $big);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--refresh' => true])->assertSuccessful();
        $this->assertSame([$big, $own, 'pending'], array_values($u->profile->fresh()->only(['photo_path', 'photo_review_path', 'photo_review_status'])));
        Storage::disk('avatars')->assertExists($own);
    }

    public function test_shrink_makes_a_small_jpeg(): void
    {
        $in = $this->jpeg(3000, 2000, 'big.jpg');
        $out = "{$this->dir}/small.jpg";
        $this->artisan('photos:localize-big', ['action' => 'shrink', 'a' => $in, 'b' => $out, '--max' => 1200])->assertSuccessful();
        $info = getimagesize($out);
        $this->assertSame([1200, 800], [$info[0], $info[1]]);
        $this->artisan('photos:localize-big', ['action' => 'shrink', 'a' => "{$this->dir}/nope.jpg", 'b' => $out])->assertFailed();
    }

    // 測試站演練抓到的：超過網站上傳像素上限（4,000 萬）的圖，shrink 也要縮得了；網站上傳的上限不變
    public function test_shrink_accepts_images_above_upload_pixel_limit(): void
    {
        $this->assertSame(40_000_000, \App\Support\AvatarImage::MAX_PIXELS);
        $in = $this->jpeg(7000, 6000, 'huge.jpg'); // 4,200 萬像素
        $out = "{$this->dir}/huge-small.jpg";
        $this->artisan('photos:localize-big', ['action' => 'shrink', 'a' => $in, 'b' => $out, '--max' => 2048])->assertSuccessful();
        $info = getimagesize($out);
        $this->assertSame(2048, max($info[0], $info[1]));
        // 一般路徑（上傳、縮圖）還是擋
        $this->expectException(\RuntimeException::class);
        \App\Support\AvatarImage::fit($in, 1200);
    }

    public function test_apply_swaps_avatar_to_local_file_and_serves_it(): void
    {
        Http::fake(['*' => Http::response('should not be fetched', 500)]);
        $legacy = 'legacy:member_photo/image/2024/huge.jpg';
        $u = $this->member(1000911, $legacy);
        $viewer = $this->member(1000912);
        $small = $this->jpeg(1200, 900, 'small.jpg');

        // 先 --dry-run：什麼都不動
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $small, '--dry-run' => true])->assertSuccessful();
        $this->assertSame($legacy, $u->profile->fresh()->photo_path);
        $this->assertSame([], Storage::disk('avatars')->allFiles());

        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $small])->assertSuccessful();
        $new = 'lg-' . sha1($legacy) . '.jpg';
        $this->assertSame($new, PhotoStore::localizedName($legacy));
        $this->assertSame($new, $u->profile->fresh()->photo_path);
        $this->assertTrue(Storage::disk('avatars')->exists($new));
        $this->assertTrue($u->profile->fresh()->photo_updated_at->gt(now()->subMinute()), '照片時間更新，瀏覽器才會抓新的');
        $log = json_decode(trim((string) Storage::disk('local')->get('localized-photos.jsonl')), true);
        $this->assertSame(['avatar', $u->id, $legacy, $new], [$log['kind'], $log['id'], $log['old'], $log['new']]);

        // 別人看得到，而且不再去 R2 抓
        $r = $this->actingAs($viewer)->get(route('photos.show', $u))->assertOk();
        $this->assertSame(filesize($small), strlen($r->getContent()));
        Http::assertNothingSent();

        // 已經換過的再跑一次：不動
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $small])->assertFailed();
    }

    public function test_apply_refuses_bad_files_and_unknown_rows(): void
    {
        $u = $this->member(1000913, 'legacy:member_photo/image/2024/huge.jpg');
        file_put_contents("{$this->dir}/not.jpg", 'this is not a jpeg');
        $png = "{$this->dir}/a.png";
        imagepng(imagecreatetruecolor(10, 10), $png);
        $wide = $this->jpeg(5000, 100, 'wide.jpg');
        foreach (["{$this->dir}/not.jpg", $png, $wide, "{$this->dir}/missing.jpg"] as $bad) {
            $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $bad])->assertFailed();
        }
        $ok = $this->jpeg(800, 600, 'ok.jpg');
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => 999999, 'c' => $ok])->assertFailed();
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'banana', 'b' => $u->id, 'c' => $ok])->assertFailed();
        $this->assertSame('legacy:member_photo/image/2024/huge.jpg', $u->profile->fresh()->photo_path);
        $this->assertSame([], Storage::disk('avatars')->allFiles());
    }

    public function test_album_photo_and_revert(): void
    {
        $u = $this->member(1000914);
        $legacy = 'legacy:member_photo/image/2024/album big.jpg';
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $u->id, 'path' => $legacy, 'status' => 'approved'])->save();
        $small = $this->jpeg(2048, 1365, 'album.jpg');

        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'album', 'b' => $ph->id, 'c' => $small])->assertSuccessful();
        $new = 'album/lg-' . sha1($legacy) . '.jpg';
        $this->assertSame($new, $ph->fresh()->path);
        $this->assertTrue(Storage::disk('avatars')->exists($new));

        $this->artisan('photos:localize-big', ['action' => 'revert', 'a' => 'album', 'b' => $ph->id])->assertSuccessful();
        $this->assertSame($legacy, $ph->fresh()->path);
        $this->assertFalse(Storage::disk('avatars')->exists($new));
        // 沒換過的、或已經還原的：revert 不動
        $this->artisan('photos:localize-big', ['action' => 'revert', 'a' => 'album', 'b' => $ph->id])->assertFailed();
    }

    // 最要緊的一條：換好以後，舊站同步（同一張舊站照片）不能把它蓋回去、也不能刪掉新檔；
    // 會員在舊站真的換了照片（路徑不同）才照舊覆蓋
    public function test_legacy_sync_keeps_localized_avatar_until_member_changes_photo(): void
    {
        Http::fake();
        $legacy = 'legacy:member_photo/image/2024/huge.jpg';
        $u = $this->member(1000915, $legacy);
        $small = $this->jpeg(1200, 900, 'small.jpg');
        $this->artisan('photos:localize-big', ['action' => 'apply', 'a' => 'avatar', 'b' => $u->id, 'c' => $small])->assertSuccessful();
        $new = PhotoStore::localizedName($legacy);

        $this->export(1000915, $legacy);
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--refresh' => true])->assertSuccessful();
        $this->assertSame($new, $u->profile->fresh()->photo_path, '同一張舊站照片：不蓋回去');
        $this->assertTrue(Storage::disk('avatars')->exists($new), '新檔還在');

        $this->export(1000915, 'legacy:member_photo/image/2026/new-one.jpg');
        $this->artisan('legacy:import-export', ['dir' => $this->dir, '--refresh' => true])->assertSuccessful();
        $this->assertSame('legacy:member_photo/image/2026/new-one.jpg', $u->profile->fresh()->photo_path, '會員在舊站換了照片：照舊覆蓋');
        $this->assertFalse(Storage::disk('avatars')->exists($new), '舊的本機檔清掉');
    }
}
