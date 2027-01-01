<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Profile;
use App\Models\User;
use App\Support\PhotoStore;
use App\Support\PhotoUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 單篇日記有照片的版面（熊叔叔 2027-01-01「照這樣改」）：直式、正方形 side，橫式 top；寬高記在縮圖旁邊的小檔
class DiaryPhotoLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PhotoUrl::$signUsing = null;
        parent::tearDown();
    }

    private function jpeg(int $w, int $h): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($w, $h));

        return (string) ob_get_clean();
    }

    private function diary(?string $path): Diary
    {
        $u = User::factory()->create(['name' => '寫日記的人']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);
        $d = new Diary;
        $d->forceFill(['user_id' => $u->id, 'title' => '標題在這', 'body' => '內文在這', 'visibility' => 'public', 'published_on' => now()->toDateString(),
            'image_path' => $path, 'image_status' => $path ? 'approved' : '', 'image_updated_at' => now()])->save();

        return $d;
    }

    private function page(Diary $d): string
    {
        return $this->actingAs($d->user)->get(route('diaries.show', $d))->assertOk()->getContent();
    }

    public function test_layout_follows_photo_shape_and_html_keeps_title_first(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        foreach (['tall' => [600, 900, 'side', 600, 900], 'square' => [500, 500, 'side', 500, 500], 'wide' => [1920, 1080, 'top photo-full', 960, 540], 'small' => [320, 220, 'top', 320, 220], 'long' => [300, 3000, 'side', 96, 960]] as $n => [$w, $h, $layout, $tw, $th]) {
            Storage::disk('avatars')->put("diary/$n.jpg", $this->jpeg($w, $h));
            $d = $this->diary("diary/$n.jpg");

            // 第一次：還不知道寬高 → 先排 top、不寫 width，網址走站內路由
            $html = $this->page($d);
            $this->assertStringContainsString('has-photo photo-top photo-unknown"', $html, $n);
            $this->assertDoesNotMatchRegularExpression('/class="diary-image"[^>]* width=/', $html, $n);
            $this->actingAs($d->user)->get(PhotoUrl::diaryRoute($d, true))->assertOk();

            // 有人看過照片以後：排法、寬高都對
            $html = $this->page($d);
            $this->assertStringContainsString('has-photo photo-' . $layout . '"', $html, $n);
            $this->assertMatchesRegularExpression('/class="diary-image"[^>]* width="' . $tw . '" height="' . $th . '"/', $html, $n);
            $this->assertTrue(strpos($html, '<h1>標題在這') < strpos($html, 'class="diary-body"') && strpos($html, 'class="diary-body"') < strpos($html, 'class="diary-image"'), $n);
            $this->assertStringContainsString('data-zoom-href', $html);
        }
    }

    public function test_diary_without_photo_is_unchanged(): void
    {
        $html = $this->page($this->diary(null));
        $this->assertStringContainsString('<article class="diary wall-card diary-single" id=', $html);
        $this->assertStringNotContainsString('has-photo', $html);
    }

    // 以前做好的縮圖沒有寬高小檔：本機還有縮圖就讀出來補上；縮圖被清掉以後小檔還在；檔案壞掉當作不知道；刪照片一起刪
    public function test_size_file_is_backfilled_survives_prune_and_is_forgotten(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        $key = PhotoStore::thumbKey('diary/old.jpg', 960, false);
        $wh = substr($key, 0, -4) . '.wh';
        $this->assertNull(PhotoStore::thumbSize('diary/old.jpg', 960, false));
        $this->assertNull(PhotoStore::thumbSize(null, 960, false));
        Storage::disk('local')->put($key, $this->jpeg(400, 700));
        $this->assertSame([400, 700], PhotoStore::thumbSize('diary/old.jpg', 960, false));
        Storage::disk('local')->assertExists($wh);
        PhotoStore::pruneThumbs(0);
        Storage::disk('local')->assertMissing($key);
        $this->assertSame([400, 700], PhotoStore::thumbSize('diary/old.jpg', 960, false));
        Storage::disk('local')->put($wh, '0x"onload=');
        $this->assertNull(PhotoStore::thumbSize('diary/old.jpg', 960, false));
        Storage::disk('local')->put($wh, '400x700');
        PhotoStore::forgetThumbs('diary/old.jpg');
        Storage::disk('local')->assertMissing($wh);
    }

    // 縮圖已經在 R2、本機沒有寬高：這一次走站內路由（才會補記），知道寬高以後才直接給 R2 網址
    public function test_r2_photo_goes_through_route_until_size_is_known(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        PhotoUrl::$signUsing = static fn (string $k): string => 'https://signed.example.test/' . $k;
        Storage::disk('avatars')->put('diary/r2.jpg', $this->jpeg(600, 900));
        $d = $this->diary('diary/r2.jpg');
        PhotoStore::pushThumbNow(PhotoStore::thumbKey('diary/r2.jpg', 960, false), 'jpeg');
        $this->assertStringNotContainsString('signed.example.test', $this->page($d));
        $this->actingAs($d->user)->get(PhotoUrl::diaryRoute($d, true))->assertOk();
        $html = $this->page($d);
        $this->assertStringContainsString('src="https://signed.example.test/', $html);
        $this->assertStringContainsString('photo-side', $html);
    }

    public function test_photo_is_not_given_to_someone_who_cannot_see_the_diary(): void
    {
        $d = $this->diary('diary/p.jpg');
        $this->assertNull(PhotoUrl::diaryPhoto($d, null));
        $d->forceFill(['visibility' => 'private'])->save();
        $this->assertNull(PhotoUrl::diaryPhoto($d->fresh(), User::factory()->create()));
    }
}
