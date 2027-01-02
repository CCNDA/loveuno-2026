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
        $owner = $this->memberWithLegacyPhoto('暫停的人', 'approved');
        $owner->forceFill(['is_active' => false])->save();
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
        // 做一張很小的 PNG，再把標頭（IHDR）的寬高改成 6000×6000（3600 萬像素，超過上限 2500 萬）並重算 CRC：getimagesize 讀到的是超大尺寸
        $im = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        $ihdr = 'IHDR' . pack('N2', 6000, 6000) . substr($png, 24, 5);
        $huge = substr($png, 0, 12) . $ihdr . pack('N', crc32($ihdr)) . substr($png, 33);
        $this->assertSame([6000, 6000], array_slice(getimagesizefromstring($huge), 0, 2));
        Http::fake(['*' => Http::response($huge, 200)]);

        $out = PhotoStore::thumb('legacy:member_photo/image/2019/huge.png');

        $this->assertNotNull($out);
        $this->assertSame($huge, $out['bytes'], '回的是原圖');
        $this->assertSame('image/png', $out['type']);
        $this->assertCount(0, Storage::disk('local')->allFiles('thumbs'), '沒有寫快取');
        $this->assertGreaterThan(PhotoStore::THUMB_MAX_PIXELS, 6000 * 6000);
    }

    // 手機原圖大小（4284×5712，2447 萬像素）要縮得出來：12/2 上公測站時就是這種圖被 2000 萬的上限擋掉、15MB 照舊整張傳
    public function test_phone_sized_original_gets_a_thumb(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $this->assertGreaterThan(4284 * 5712, PhotoStore::THUMB_MAX_PIXELS);
        $this->assertLessThan(4284 * 5712, PhotoStore::THUMB_BIG_PIXELS, '這種大小要走「暫時加記憶體」那條');
        $big = $this->phoneJpeg();
        Http::fake(['*' => Http::response($big, 200)]);

        $out = PhotoStore::thumb('legacy:member_photo/image/2019/phone.jpg');

        $this->assertNotNull($out);
        $info = getimagesizefromstring($out['bytes']);
        $this->assertSame([320, 320], [$info[0], $info[1]]);
        $this->assertCount(1, array_filter(Storage::disk('local')->allFiles('thumbs'), fn ($f) => str_ends_with($f, '.jpg')));
    }

    private function phoneJpeg(): string
    {
        $im = imagecreatetruecolor(4284, 5712);
        ob_start();
        imagejpeg($im, null, 60);
        $big = (string) ob_get_clean();
        imagedestroy($im);

        return $big;
    }

    // 記憶體上限調不上去（例如被 php-fpm 的 php_admin_value 鎖住）：大圖不解碼、回原圖、不寫快取（小布 2026-12-02 審查）
    public function test_big_image_returns_original_when_memory_limit_cannot_be_raised(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->phoneJpeg();
        Http::fake(['*' => Http::response($big, 200)]);
        PhotoStore::$raiseMemoryUsing = fn (string $to) => false;
        try {
            $out = PhotoStore::thumb('legacy:member_photo/image/2019/phone.jpg');
        } finally {
            PhotoStore::$raiseMemoryUsing = null;
        }

        $this->assertSame(strlen($big), strlen($out['bytes']), '回的是原圖');
        $this->assertCount(0, array_filter(Storage::disk('local')->allFiles('thumbs'), fn ($f) => str_ends_with($f, '.jpg')), '沒有寫快取');
    }

    // 小圖不用鎖：鎖被別人拿著也照樣做得出縮圖
    public function test_small_images_do_not_wait_for_the_big_image_lock(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake(['*' => Http::response($this->bigJpeg(800, 800), 200)]);
        Storage::disk('local')->makeDirectory('thumbs');
        $held = fopen(Storage::disk('local')->path('thumbs/.big.lock'), 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            $small = PhotoStore::thumb('legacy:member_photo/image/2019/small.jpg');
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame(320, getimagesizefromstring($small['bytes'])[0]);
    }

    // 已經有別的請求在解大圖（鎖被拿走）：這一次給原圖、不寫快取；鎖放掉之後就做得出縮圖
    public function test_only_one_big_image_is_decoded_at_a_time(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->phoneJpeg();
        Http::fake(['*' => Http::response($big, 200)]);
        Storage::disk('local')->makeDirectory('thumbs');
        $held = fopen(Storage::disk('local')->path('thumbs/.big.lock'), 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            $out = PhotoStore::thumb('legacy:member_photo/image/2019/phone.jpg');
            $this->assertSame(strlen($big), strlen($out['bytes']), '鎖被別人拿著：回原圖');
            $this->assertCount(0, array_filter(Storage::disk('local')->allFiles('thumbs'), fn ($f) => str_ends_with($f, '.jpg')));
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $again = PhotoStore::thumb('legacy:member_photo/image/2019/phone.jpg');
        $info = getimagesizefromstring($again['bytes']);
        $this->assertSame([320, 320], [$info[0], $info[1]], '鎖放掉後做得出縮圖');
    }

    public function test_raise_memory_limit_only_goes_up(): void
    {
        $before = ini_get('memory_limit');
        try {
            ini_set('memory_limit', '1024M');
            $this->assertTrue(PhotoStore::raiseMemoryLimit('512M'));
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

    // 相簿格子也用縮圖（Asana 1220767466375779）：480 正方形、只去 R2 抓一次；點開的大圖照舊；權限同一套
    public function test_album_grid_uses_thumb_with_same_visibility(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->bigJpeg();
        Http::fake([self::BASE . '/member_photo/image/2019/album.jpg' => Http::response($big, 200), '*' => Http::response('nope', 404)]);
        $owner = $this->memberWithLegacyPhoto('有相簿的人');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);
        $ph = new \App\Models\AlbumPhoto;
        $ph->forceFill(['user_id' => $owner->id, 'path' => 'legacy:member_photo/image/2019/album.jpg', 'status' => 'approved'])->save();

        $r = $this->actingAs($viewer)->get(route('album.show', $ph) . '?s=t')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $info = getimagesizefromstring($r->getContent());
        $this->assertSame([480, 480], [$info[0], $info[1]]);
        $this->assertLessThan(strlen($big) / 3, strlen($r->getContent()));
        $this->actingAs($viewer)->get(route('album.show', $ph) . '?s=t')->assertOk();
        Http::assertSentCount(1);
        // 點開看大圖：原圖
        $this->assertSame(strlen($big), strlen($this->actingAs($viewer)->get(route('album.show', $ph))->assertOk()->getContent()));

        // 被退回的照片：別人連縮圖也看不到（就算縮圖已經在快取裡）
        $ph->forceFill(['status' => 'rejected'])->save();
        $this->actingAs($viewer)->get(route('album.show', $ph) . '?s=t')->assertNotFound();
        auth()->logout();
        $this->get(route('album.show', $ph) . '?s=t')->assertRedirect('/login');

        // 畫面：會員頁相簿、管理相簿的格子要的是縮圖；連出去的大圖連結不帶 s=t
        $ph->forceFill(['status' => 'approved'])->save();
        $html = $this->actingAs($viewer)->get(route('members.show', ['user' => $owner->id, 'tab' => 'album']))->assertOk()->getContent();
        $url = route('album.show', $ph);
        if (str_contains($html, $url)) {
            $this->assertStringContainsString('<img src="' . $url . '?s=t"', $html);
            // 大圖在同一頁放大（zoom.js），不開新視窗（公測回饋 2026-12-04）
            // 乙案（小布 12/19 審查）：相簿不是公開內容，原圖走站內路由（每次檢查權限）；放大群組沿用 main 的 data-zoom-group
            $this->assertStringContainsString('<a href="' . $url . '" data-zoom-href data-zoom-group="album">', $html);
            $this->assertStringNotContainsString(self::BASE . '/member_photo/image/2019/album.jpg', $html);
            $this->assertStringNotContainsString('target="_blank"', substr($html, strpos($html, 'album-grid'), 2000));
        }
        $mine = $this->actingAs($owner)->get(route('album.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('<img src="' . $url . '?s=t"', $mine);
    }

    // 舊站照片單檔大小上限（Asana 1220767466375779）：超過的當作沒有這張（404），縮圖也不做、不快取；沒超過的照常
    public function test_legacy_photo_over_size_limit_is_not_served(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->bigJpeg();
        Http::fake([self::BASE . '/member_photo/image/2019/big.jpg' => Http::response($big, 200), '*' => Http::response('nope', 404)]);
        $owner = $this->memberWithLegacyPhoto('大檔案的人');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);
        $keep = PhotoStore::$legacyMaxBytes;
        $this->assertSame(20 * 1024 * 1024, $keep);
        try {
            PhotoStore::$legacyMaxBytes = strlen($big) - 1;
            \Illuminate\Support\Facades\Log::spy();
            $this->actingAs($viewer)->get(route('photos.show', $owner))->assertNotFound();
            $this->actingAs($viewer)->get(route('photos.show', $owner) . '?s=t')->assertNotFound();
            // 被擋的記一行 log：有儲存路徑和大小，沒有完整網址（小布 2026-12-03）
            \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'legacy photo over size limit'
                && $c['path'] === 'legacy:member_photo/image/2019/big.jpg' && $c['bytes'] === strlen($big) && ! str_contains(json_encode($c), 'http'))->atLeast()->once();
            $this->assertSame([], Storage::disk('local')->allFiles('thumbs'), '太大的不做縮圖、不留快取');

            PhotoStore::$legacyMaxBytes = strlen($big);
            $this->actingAs($viewer)->get(route('photos.show', $owner))->assertOk();
        } finally {
            PhotoStore::$legacyMaxBytes = $keep;
        }
    }

    // 標頭就說很大的（Content-Length）：不看內容直接擋
    public function test_legacy_photo_with_huge_content_length_is_rejected(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake([self::BASE . '/member_photo/image/2019/big.jpg' => Http::response($this->bigJpeg(200, 200), 200, ['Content-Length' => (string) (PhotoStore::$legacyMaxBytes + 1)]),
            '*' => Http::response('nope', 404)]);
        $owner = $this->memberWithLegacyPhoto('標頭很大的人');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);

        $this->actingAs($viewer)->get(route('photos.show', $owner))->assertNotFound();
    }

    // 日記附圖的縮小版（Asana 1220767466375779）：長邊 960、不裁切、只抓一次 R2；不帶 s 是原圖；權限同一套
    public function test_diary_image_medium_is_fitted_not_cropped_and_cached(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        $big = $this->bigJpeg(2400, 1200);
        Http::fake([self::BASE . '/member_photo/image/2019/diary.jpg' => Http::response($big, 200), '*' => Http::response('nope', 404)]);
        $owner = $this->memberWithLegacyPhoto('寫日記的人');
        $viewer = User::factory()->create();
        Profile::create(['user_id' => $viewer->id, 'gender' => '男']);
        $d = $owner->diaries()->create(['title' => '有附圖', 'body' => '內文', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $d->forceFill(['image_path' => 'legacy:member_photo/image/2019/diary.jpg', 'image_updated_at' => now()])->save();

        $r = $this->actingAs($viewer)->get(route('diaries.image', $d) . '?s=m')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $info = getimagesizefromstring($r->getContent());
        $this->assertSame([960, 480], [$info[0], $info[1]], '等比例縮小、沒有裁成正方形');
        $this->assertLessThan(strlen($big) / 2, strlen($r->getContent()));
        $this->actingAs($viewer)->get(route('diaries.image', $d) . '?s=m')->assertOk();
        Http::assertSentCount(1);
        $this->assertSame(strlen($big), strlen($this->actingAs($viewer)->get(route('diaries.image', $d))->assertOk()->getContent()), '不帶 s 是原圖');

        // 畫面：牆上的卡片要縮小版；單篇頁顯示縮小版、連結是原圖
        $wall = $this->actingAs($viewer)->get('/')->assertOk()->getContent();
        if (str_contains($wall, route('diaries.image', $d))) {
            $this->assertMatchesRegularExpression('#<img class="diary-image" src="' . preg_quote(route('diaries.image', $d), '#') . '\\?v=\\d+&amp;s=m"#', $wall);
        }
        $show = $this->actingAs($viewer)->get(route('diaries.show', $d))->assertOk()->getContent();
        // 乙案（小布 12/19 審查）：日記要登入才看得到，原圖走站內路由
        $this->assertMatchesRegularExpression('#<a class="diary-image-link" href="' . preg_quote(route('diaries.image', $d), '#') . '\\?v=\\d+" data-zoom-href>#', $show);
        $this->assertStringNotContainsString(self::BASE . '/member_photo/image/2019/diary.jpg', $show);
        $this->assertMatchesRegularExpression('#<img class="diary-image" src="' . preg_quote(route('diaries.image', $d), '#') . '\\?v=\\d+&amp;s=m"#', $show);

        // 只給自己看的日記：別人連縮小版也拿不到（就算快取裡已經有）
        $d->forceFill(['visibility' => 'private'])->save();
        $this->actingAs($viewer)->get(route('diaries.image', $d) . '?s=m')->assertNotFound();
    }

    // 正方形縮圖和不裁切的縮小版，同一張、同一個尺寸也是兩個快取檔
    public function test_crop_and_fit_use_different_cache_files(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake([self::BASE . '/member_photo/image/2019/big.jpg' => Http::response($this->bigJpeg(1600, 800), 200), '*' => Http::response('nope', 404)]);
        $a = PhotoStore::thumb('legacy:member_photo/image/2019/big.jpg', 480);
        $b = PhotoStore::thumb('legacy:member_photo/image/2019/big.jpg', 480, false);
        $ia = getimagesizefromstring($a['bytes']);
        $ib = getimagesizefromstring($b['bytes']);
        $this->assertSame([480, 480], [$ia[0], $ia[1]]);
        $this->assertSame([480, 240], [$ib[0], $ib[1]]);
        $this->assertCount(2, Storage::disk('local')->allFiles('thumbs'));
    }

    // 縮圖快取上限（Asana 1220767466375779）：超過就從最舊的刪到上限以下；沒超過不動；鎖檔不碰
    public function test_prune_thumbs_deletes_oldest_until_under_limit(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $root = $disk->path('');
        foreach (['aa/old.jpg' => 400, 'bb/mid.jpg' => 300, 'cc/new.jpg' => 200] as $name => $age) {
            $disk->put('thumbs/' . $name, str_repeat('x', 1000));
            touch($root . 'thumbs/' . $name, time() - $age);
        }
        $disk->put('thumbs/.big.lock', '');

        $this->assertSame([0, 0, 3000], PhotoStore::pruneThumbs(3000), '剛好等於上限：不刪');
        $this->assertSame([1, 1000, 2000], PhotoStore::pruneThumbs(2500));
        $this->assertFalse($disk->exists('thumbs/aa/old.jpg'), '最舊的先刪');
        $this->assertTrue($disk->exists('thumbs/bb/mid.jpg') && $disk->exists('thumbs/cc/new.jpg'));
        $this->assertSame([2, 2000, 0], PhotoStore::pruneThumbs(0));
        $this->assertTrue($disk->exists('thumbs/.big.lock'), '鎖檔不刪');
        $this->assertSame([0, 0, 0], PhotoStore::pruneThumbs(100), '空的也不出錯');
    }

    public function test_prune_command_uses_option_and_reports(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('thumbs/aa/a.jpg', str_repeat('x', 2 * 1024 * 1024));
        Storage::disk('local')->put('thumbs/bb/b.jpg', str_repeat('x', 2 * 1024 * 1024));
        touch(Storage::disk('local')->path('thumbs/aa/a.jpg'), time() - 100);

        $this->artisan('thumbs:prune', ['--max-mb' => 3])->expectsOutputToContain('刪 1 個')->assertExitCode(0);
        $this->assertFalse(Storage::disk('local')->exists('thumbs/aa/a.jpg'));
        $this->assertTrue(Storage::disk('local')->exists('thumbs/bb/b.jpg'));
        $this->artisan('thumbs:prune', ['--max-mb' => 0])->assertExitCode(1);
        $this->assertTrue(Storage::disk('local')->exists('thumbs/bb/b.jpg'), '上限給錯不會亂刪');
        // 排程有掛上
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'thumbs:prune'));
        $this->assertCount(1, $events);
    }

    // 快取命中時：修改時間早於 1 天的 touch 成現在（不會被 prune 當舊的刪掉）；一天內的不動
    public function test_cache_hit_touches_only_files_older_than_a_day(): void
    {
        Storage::fake('local');
        config(['loveuno.legacy_photo_url' => self::BASE]);
        Http::fake([self::BASE . '/member_photo/image/2019/big.jpg' => Http::response($this->bigJpeg(800, 600), 200), '*' => Http::response('nope', 404)]);
        $path = 'legacy:member_photo/image/2019/big.jpg';
        PhotoStore::thumb($path);
        $disk = Storage::disk('local');
        $file = collect($disk->allFiles('thumbs'))->first(fn ($f) => str_ends_with($f, '.jpg'));
        $this->assertNotNull($file);

        $recent = time() - 3600;
        touch($disk->path($file), $recent);
        clearstatcache();
        PhotoStore::thumb($path);
        clearstatcache();
        $this->assertSame($recent, $disk->lastModified($file), '一天內的不重寫時間');

        touch($disk->path($file), time() - 2 * 86400);
        clearstatcache();
        PhotoStore::thumb($path);
        clearstatcache();
        $this->assertGreaterThan(time() - 60, $disk->lastModified($file), '超過一天的更新成現在');
        Http::assertSentCount(1);
    }
}
