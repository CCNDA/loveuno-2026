<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\PhotoStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 頭像縮圖（熊叔叔 2026-12-02「愛諾園 beta 載入有點慢」：舊站搬來的頭像每張都把 R2 原始大圖整張傳下來）
class PhotoThumbTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://img.example.test';

    private function bigJpeg(int $w = 1600, int $h = 1200): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($im, null, 95);

        return (string) ob_get_clean();
    }

    private function memberWithLegacyPhoto(string $name, string $status = 'approved'): User
    {
        $u = User::factory()->create(['name' => $name]);
        $p = Profile::create(['user_id' => $u->id, 'gender' => '女']);
        $p->forceFill(['photo_path' => 'legacy:member_photo/image/2019/big.jpg', 'photo_status' => $status, 'photo_updated_at' => now()])->save();

        return $u;
    }

    public function test_thumb_is_small_square_jpeg_and_fetched_from_r2_only_once(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->bigJpeg();
        Http::fake([self::BASE . '/member_photo/image/2019/big.jpg' => Http::response($big, 200), '*' => Http::response('nope', 404)]);
        $owner = $this->memberWithLegacyPhoto('有大圖的人');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);

        $r = $this->actingAs($viewer)->get(route('photos.show', $owner) . '?s=t')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('max-age=604800', (string) $r->headers->get('Cache-Control'));
        $info = getimagesizefromstring($r->getContent());
        $this->assertSame([320, 320], [$info[0], $info[1]]);
        $this->assertLessThan(strlen($big) / 4, strlen($r->getContent()), '縮圖要比原圖小很多');

        // 第二次：直接讀本機的縮圖，不再去 R2 抓
        $this->actingAs($viewer)->get(route('photos.show', $owner) . '?s=t')->assertOk();
        Http::assertSentCount(1);

        // 不帶 s=t：照舊給原圖（放大看、審核用）
        $full = $this->actingAs($viewer)->get(route('photos.show', $owner))->assertOk();
        $this->assertSame(strlen($big), strlen($full->getContent()));
    }

    // 縮圖的權限跟大圖一樣：審核中的照片別人看不到；沒登入不能看
    public function test_thumb_follows_same_visibility_rules(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake(['*' => Http::response($this->bigJpeg(400, 400), 200)]);
        $owner = $this->memberWithLegacyPhoto('審核中的人', 'pending');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);

        $this->actingAs($viewer)->get(route('photos.show', $owner) . '?s=t')->assertNotFound();
        $this->actingAs($owner)->get(route('photos.show', $owner) . '?s=t')->assertOk();
        auth()->logout();
        $this->get(route('photos.show', $owner) . '?s=t')->assertRedirect('/login');
    }

    // 換了照片（路徑不同）：拿到的是新圖的縮圖，不是舊的快取；原圖抓不到就是 404、不留壞的快取
    public function test_cache_is_keyed_by_path_and_failures_are_not_cached(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake([self::BASE . '/member_photo/image/2019/a.jpg' => Http::response($this->bigJpeg(500, 500), 200), '*' => Http::response('nope', 404)]);

        $this->assertNotNull(PhotoStore::thumb('legacy:member_photo/image/2019/a.jpg'));
        $this->assertNull(PhotoStore::thumb('legacy:member_photo/image/2019/missing.jpg'));
        $this->assertCount(1, Storage::disk('local')->allFiles('thumbs'));
        $this->assertNull(PhotoStore::thumb(null));
    }

    // 宣稱尺寸超大的圖：不解碼、直接回原圖、不寫快取（解碼會把記憶體用完，那是接不到的 fatal；小布 2026-12-02 審查）
    public function test_huge_image_is_returned_as_is_without_decoding_or_caching(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        // 做一張很小的 PNG，再把標頭（IHDR）的寬高改成 7000×7000（4900 萬像素，超過上限 4000 萬）並重算 CRC：getimagesize 讀到的是超大尺寸
        $im = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        $ihdr = 'IHDR' . pack('N2', 7000, 7000) . substr($png, 24, 5);
        $huge = substr($png, 0, 12) . $ihdr . pack('N', crc32($ihdr)) . substr($png, 33);
        $this->assertSame([7000, 7000], array_slice(getimagesizefromstring($huge), 0, 2));
        Http::fake(['*' => Http::response($huge, 200)]);

        $out = PhotoStore::thumb('legacy:member_photo/image/2019/huge.png');

        $this->assertNotNull($out);
        $this->assertSame($huge, $out['bytes'], '回的是原圖');
        $this->assertSame('image/png', $out['type']);
        $this->assertCount(0, Storage::disk('local')->allFiles('thumbs'), '沒有寫快取');
        $this->assertGreaterThan(PhotoStore::THUMB_MAX_PIXELS, 7000 * 7000);
    }

    // 手機原圖大小（4284×5712，2447 萬像素）要縮得出來：12/2 上公測站時就是這種圖被 2000 萬的上限擋掉、15MB 照舊整張傳
    public function test_phone_sized_original_gets_a_thumb(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $this->assertGreaterThan(4284 * 5712, PhotoStore::THUMB_MAX_PIXELS);
        $this->assertLessThan(4284 * 5712, PhotoStore::THUMB_BIG_PIXELS, '這種大小要走「暫時加記憶體」那條');
        $im = imagecreatetruecolor(4284, 5712);
        ob_start();
        imagejpeg($im, null, 60);
        $big = (string) ob_get_clean();
        imagedestroy($im);
        Http::fake(['*' => Http::response($big, 200)]);

        $out = PhotoStore::thumb('legacy:member_photo/image/2019/phone.jpg');

        $this->assertNotNull($out);
        $info = getimagesizefromstring($out['bytes']);
        $this->assertSame([320, 320], [$info[0], $info[1]]);
        $this->assertCount(1, Storage::disk('local')->allFiles('thumbs'));
    }

    public function test_raise_memory_limit_only_goes_up(): void
    {
        $before = ini_get('memory_limit');
        try {
            ini_set('memory_limit', '1024M');
            PhotoStore::raiseMemoryLimit('512M');
            $this->assertSame('1024M', ini_get('memory_limit'), '已經比較大就不往下調');
            ini_set('memory_limit', '256M');
            PhotoStore::raiseMemoryLimit('512M');
            $this->assertSame('512M', ini_get('memory_limit'));
            ini_set('memory_limit', '-1');
            PhotoStore::raiseMemoryLimit('512M');
            $this->assertSame('-1', ini_get('memory_limit'), '不限制的不動');
        } finally {
            ini_set('memory_limit', (string) $before);
        }
    }

    public function test_avatar_markup_asks_for_thumb(): void
    {
        Storage::fake('local');
        $owner = $this->memberWithLegacyPhoto('頭像的人');
        $html = $this->actingAs($owner)->get(route('center.account'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/photos/' . $owner->id . '\?v=\d+&amp;s=t"#', $html);
    }
}
