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

// 單篇日記有照片的版面（熊叔叔 2027-01-01「照這樣改」）：直式、正方形 side，橫式 top；寬高直接讀縮圖的檔頭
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

    public function test_layout_follows_photo_shape_and_photo_is_before_title(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        foreach (['tall' => [600, 900, 'side', 600, 900], 'square' => [500, 500, 'side', 500, 500], 'wide' => [1920, 1080, 'top photo-full', 960, 540], 'small' => [320, 220, 'top', 320, 220], 'long' => [300, 3000, 'side', 96, 960], 'hair' => [10, 9600, 'side', 1, 960], 'odd' => [333, 1000, 'side', 320, 960]] as $n => [$w, $h, $layout, $tw, $th]) {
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
            // 作者 → 照片 → 標題 → 內文：照片要在標題前面，文字才繞得過去（手機、橫式的畫面照片在作者上面，讀屏是先唸作者；照片有替代文字）
            $at = array_map(fn ($x) => strpos($html, $x), ['class="wall-author"', 'class="diary-image"', '<h1>標題在這', 'class="diary-body"']);
            $sorted = $at;
            sort($sorted);
            $this->assertNotContains(false, $at, $n);
            $this->assertSame($sorted, $at, $n);
            // 照片在左邊的才寫寬度：載完以前先留好位置；最高 640px，不放大
            $w = round(min($tw, 640 * $tw / $th), 3); // 不取整數：1×960 的照片要是 0.667px 寬，取成 1px 就會變成 960px 高
            $layout === 'side' ? $this->assertStringContainsString('style="--photo-w: ' . $w . 'px"', $html, $n) : $this->assertStringNotContainsString('--photo-w', $html, $n);
            $this->assertStringContainsString('data-zoom-href', $html);
            if ($dir = getenv('DIARY_HTML_DIR')) { // 給 tests/browser/diary_photo.py 用真的瀏覽器量
                file_put_contents("$dir/$n.html", $html);
            }
        }
    }

    public function test_diary_without_photo_is_unchanged(): void
    {
        $html = $this->page($this->diary(null));
        $this->assertStringContainsString('<article class="diary wall-card diary-single" id=', $html);
        $this->assertStringNotContainsString('has-photo', $html);
    }

    // 寬高只從本機的縮圖讀，不另外留檔：沒有縮圖、縮圖被清掉、刪了照片、檔案寫到一半都當作不知道，不會猜錯
    public function test_size_is_read_from_the_thumb_itself_and_leaves_no_extra_file(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        $local = Storage::disk('local');
        $size = fn () => PhotoStore::thumbSize('diary/old.jpg', 960, false);
        $key = PhotoStore::thumbKey('diary/old.jpg', 960, false);
        $this->assertNull($size());
        $this->assertNull(PhotoStore::thumbSize(null, 960, false));

        $jpeg = $this->jpeg(600, 900);
        $local->put($key, $jpeg);
        $this->assertSame([600, 900], $size());
        $this->assertSame([$key], $local->allFiles('thumbs'), '不留第二份檔案');

        // 寫到一半：每一種長度都只會是「不知道」或正確的寬高，不會讀出別的數字
        foreach (range(0, strlen($jpeg) - 1, 7) as $n) {
            $local->put($key, substr($jpeg, 0, $n));
            $this->assertContains($size(), [null, [600, 900]], "前 {$n} bytes");
        }
        $local->put($key, '這不是圖片');
        $this->assertNull($size());

        $local->put($key, $jpeg);
        PhotoStore::pruneThumbs(0);
        $this->assertNull($size());
        $local->put($key, $jpeg);
        PhotoStore::forgetThumbs('diary/old.jpg');
        $this->assertNull($size());
        $this->assertSame([], $local->allFiles('thumbs'));
    }

    // 縮圖被清掉：那一次走站內路由重做，再打開就排對；換照片、刪照片以後舊照片什麼都不留
    public function test_pruned_then_reopened_and_replace_or_remove_leaves_nothing(): void
    {
        Storage::fake('local');
        Storage::fake('avatars');
        Storage::disk('avatars')->put('diary/a.jpg', $this->jpeg(600, 900));
        $d = $this->diary('diary/a.jpg');
        $this->actingAs($d->user)->get(PhotoUrl::diaryRoute($d, true))->assertOk();
        $this->assertStringContainsString('photo-side', $this->page($d));
        PhotoStore::pruneThumbs(0);
        $this->assertStringContainsString('photo-unknown', $this->page($d));
        $this->actingAs($d->user)->get(PhotoUrl::diaryRoute($d, true))->assertOk();
        $this->assertStringContainsString('photo-side', $this->page($d));

        $form = ['title' => '標題', 'body' => '內文', 'visibility' => 'public'];
        $this->actingAs($d->user)->put(route('diaries.update', $d), $form + ['image' => \Illuminate\Http\UploadedFile::fake()->image('b.jpg', 900, 600)])->assertRedirect();
        $this->assertSame([], Storage::disk('local')->allFiles('thumbs'));
        $d->refresh();
        $this->assertNotSame('diary/a.jpg', $d->image_path);
        $this->actingAs($d->user)->get(PhotoUrl::diaryRoute($d, true))->assertOk();
        $this->assertStringContainsString('photo-top photo-full', $this->page($d));
        $this->actingAs($d->user)->put(route('diaries.update', $d), $form + ['remove_image' => 1])->assertRedirect();
        $this->assertSame([], Storage::disk('local')->allFiles('thumbs'));
        $this->assertStringNotContainsString('has-photo', $this->page($d->fresh()));
    }

    // 縮圖已經在 R2、本機沒有寬高：這一次走站內路由（才會做本機縮圖），知道寬高以後才直接給 R2 網址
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
