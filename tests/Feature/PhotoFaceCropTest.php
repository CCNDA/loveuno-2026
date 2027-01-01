<?php

namespace Tests\Feature;

use App\Models\LoveStory;
use App\Models\Profile;
use App\Models\User;
use App\Support\FaceFocus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 大頭照以臉為中心裁切（熊叔叔 2027-01-01「應該要能自動對焦到臉部」）。找臉程式用假的，印出固定位置
class PhotoFaceCropTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        $this->dir = sys_get_temp_dir() . '/facetest-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // 假的找臉程式：把從標準輸入收到的圖留一份，再印 $json。$before＝收圖之前先做的事
    private function faceTool(string $json, int $exit = 0, string $before = ''): void
    {
        file_put_contents($this->dir . '/face.sh', "echo \"\$1\" > {$this->dir}/arg.txt\n{$before}\ncat > {$this->dir}/seen.jpg\necho '{$json}'\nexit {$exit}\n");
        config(['loveuno.face.python' => '/bin/sh', 'loveuno.face.script' => $this->dir . '/face.sh']);
    }

    // 白底圖，紅色方塊當作臉；$exif＝手機橫著存、靠 EXIF 轉正
    private function photo(int $w, int $h, int $cx, int $cy, int $size, bool $sideways = false): UploadedFile
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, $cx - $size, $cy - $size, $cx + $size, $cy + $size, imagecolorallocate($im, 255, 0, 0));
        $path = $this->dir . '/up.jpg';
        imagejpeg($sideways ? imagerotate($im, 90, 0) : $im, $path, 95);
        if ($sideways) { // 補一段 Orientation=6（要順時針轉 90 度才是正的）
            $exif = "Exif\0\0MM\0\x2a\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
            $jpg = file_get_contents($path);
            file_put_contents($path, substr($jpg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpg, 2));
        }

        return new UploadedFile($path, 'me.jpg', 'image/jpeg', null, true);
    }

    // 上傳後，紅色方塊在成品裡的中心（0～600）；整塊被切掉回 null
    private function upload(UploadedFile $file): ?array
    {
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '男']);
        $this->actingAs($u)->post(route('photo.update'), ['photo' => $file])->assertSessionHasNoErrors()->assertSessionHas('status');
        $im = imagecreatefromstring(Storage::disk('avatars')->get($u->profile->fresh()->photo_path));
        $this->assertSame([600, 600], [imagesx($im), imagesy($im)]);
        $xs = $ys = [];
        for ($y = 0; $y < 600; $y += 5) {
            for ($x = 0; $x < 600; $x += 5) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 16) & 255) > 180 && (($c >> 8) & 255) < 90) {
                    [$xs[], $ys[]] = [$x, $y];
                }
            }
        }

        return $xs === [] ? null : [(int) round(array_sum($xs) / count($xs)), (int) round(array_sum($ys) / count($ys))];
    }

    public function test_portrait_photo_is_cropped_around_the_face(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":35}');
        [$x, $y] = $this->upload($this->photo(600, 1800, 300, 630, 50)); // 臉在由上往下 35%，置中裁剛好切掉
        $this->assertEqualsWithDelta(300, $x, 10);
        $this->assertEqualsWithDelta(300, $y, 10);
    }

    public function test_face_near_an_edge_stays_inside(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":5}');
        [, $y] = $this->upload($this->photo(600, 1200, 300, 60, 50));
        $this->assertEqualsWithDelta(60, $y, 10, '貼著上緣，不會裁到圖外面');

        $this->faceTool('{"faces":1,"x":92,"y":50}');
        [$x] = $this->upload($this->photo(1200, 600, 1104, 300, 50));
        $this->assertEqualsWithDelta(504, $x, 10, '橫式照片臉在右邊');
    }

    public function test_sideways_phone_photo_is_turned_before_looking_for_the_face(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":20}');
        [$x, $y] = $this->upload($this->photo(600, 1800, 300, 360, 50, true));
        $this->assertEqualsWithDelta(300, $x, 12);
        $this->assertEqualsWithDelta(300, $y, 12);
        [$w, $h] = getimagesize($this->dir . '/seen.jpg');
        $this->assertSame([320, 960], [$w, $h], '給找臉程式的是轉正、縮小過的圖');
    }

    public function test_without_a_face_portrait_keeps_the_upper_part_and_landscape_stays_centered(): void
    {
        foreach (['none' => fn () => $this->faceTool('{"faces":0,"x":null,"y":null}'), 'fail' => fn () => $this->faceTool('', 1),
            'missing' => fn () => config(['loveuno.face.python' => '/no/such', 'loveuno.face.script' => '/no/such'])] as $case => $set) {
            $set();
            $this->assertNotNull($r = $this->upload($this->photo(600, 1200, 300, 150, 50)), $case); // 置中會切掉上面 300
            $this->assertEqualsWithDelta(90, $r[1], 10, $case); // 中心 30%＝360，框從 60 開始
            $this->assertEqualsWithDelta(300, $this->upload($this->photo(1200, 600, 600, 300, 50))[0], 10, $case);
        }
    }

    public function test_photo_is_piped_in_and_never_written_to_disk(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":50}');
        $list = fn () => array_diff(scandir(sys_get_temp_dir()), ['.', '..']);
        $local = fn () => iterator_count(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(storage_path('app'), \FilesystemIterator::SKIP_DOTS)));
        [$before, $files] = [$list(), $local()];
        $this->upload($this->photo(600, 900, 300, 450, 50));
        $this->assertSame("-\n", file_get_contents($this->dir . '/arg.txt'));
        $this->assertSame([], preg_grep('/^(face|lu)/', array_diff($list(), $before)), '系統暫存資料夾沒有多出照片');
        $this->assertSame($files, $local(), '程式自己的資料夾也沒有');
        $seen = imagecreatefromjpeg($this->dir . '/seen.jpg'); // 收到的是完整的圖
        $this->assertSame([600, 900], [imagesx($seen), imagesy($seen)]);
        $this->assertGreaterThan(200, imagecolorat($seen, 300, 450) >> 16 & 255);
    }

    // 找臉程式沒讀圖就結束、逾時、回亂七八糟的東西：都照預設位置裁，上傳成功
    public function test_tool_that_quits_early_hangs_or_talks_nonsense_falls_back(): void
    {
        config(['loveuno.face.timeout' => 1]);
        $cases = ['沒讀圖就失敗' => ['', 'exit 1'], '沒讀圖就正常結束' => ['', 'exit 0'], '關掉輸入再失敗' => ['', "exec 0<&-\nexit 3"],
            '逾時' => ['{"faces":1,"x":50,"y":90}', 'sleep 5'], '不是 JSON' => ['<html>oops</html>', ''], '不是數字' => ['{"faces":1,"x":"左","y":[]}', ''], '空的' => ['', '']];
        foreach ($cases as $case => [$json, $before]) {
            $this->faceTool($json, 0, $before);
            $this->assertEqualsWithDelta(90, $this->upload($this->photo(600, 1200, 300, 150, 50))[1], 10, $case);
        }
    }

    // 結果不完整或不合理：不猜、不夾到邊邊，當作沒找到。愛的見證用同一支（檔名那條路），也一樣
    public function test_unreasonable_results_are_ignored(): void
    {
        $this->photo(600, 1200, 300, 150, 50);
        $file = $this->dir . '/up.jpg';
        foreach (['{"faces":0,"x":50,"y":90}', '{"faces":1,"x":999,"y":-1}', '{"faces":1,"x":50,"y":101}', '{"faces":1,"x":-1,"y":50}', '{"x":50,"y":90}',
            '{"faces":"1","x":50,"y":90}', '{"faces":1,"x":"50","y":90}', '{"faces":1,"x":true,"y":90}', '{"faces":1,"x":50}', '[1,50,90]', '5'] as $json) {
            $this->faceTool($json);
            $this->assertNull(FaceFocus::findInImage('x'), $json);
            $this->assertNull(FaceFocus::find($file), $json);
        }
        $this->faceTool('{"faces":1,"x":999,"y":-1}');
        $this->assertEqualsWithDelta(90, $this->upload($this->photo(600, 1200, 300, 150, 50))[1], 10, '上傳照預設位置裁');

        foreach (['{"faces":1,"x":0,"y":100}' => [0, 100], '{"faces":3,"x":12.6,"y":50}' => [12, 50]] as $json => $want) {
            $this->faceTool($json);
            $this->assertSame($want, FaceFocus::findInImage('x'), $json);
        }
    }

    public function test_love_story_keeps_focus_empty_when_the_result_is_unreasonable(): void
    {
        $this->faceTool('{"faces":1,"x":999,"y":-1}');
        $u = User::factory()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '男', 'birth_year' => 1990]);
        $w = User::factory()->create();
        Profile::create(['user_id' => $w->id, 'gender' => '女', 'birth_year' => 1990]);
        $send = function (string $title) use ($u, $w): LoveStory {
            $this->actingAs($u)->post(route('love-stories.store'), ['male_id' => $u->id, 'female_id' => $w->id, 'title' => $title, 'body' => str_repeat('感謝主', 20), 'photo' => $this->photo(600, 900, 300, 200, 50)])->assertSessionHasNoErrors();

            return LoveStory::latest('id')->first();
        };
        $s = $send('第一篇');
        $this->assertNotNull($s->photo_path);
        $this->assertNull($s->photo_focus_x);
        $this->assertNull($s->photo_focus_y);
        $this->faceTool('{"faces":1,"x":40,"y":22}'); // 對照：合理的結果有存
        $this->assertSame([40, 22], [(int) ($t = $send('第二篇'))->photo_focus_x, (int) $t->photo_focus_y]);
    }

    // 圖比管線的緩衝區大很多、程式又不讀：不會卡住，也不會變成錯誤
    public function test_big_image_to_a_tool_that_does_not_read_it(): void
    {
        $this->faceTool('', 0, 'exit 1');
        $im = imagecreatetruecolor(900, 900);
        mt_srand(1);
        for ($y = 0; $y < 900; $y++) {
            for ($x = 0; $x < 900; $x++) {
                imagesetpixel($im, $x, $y, mt_rand(0, 0xFFFFFF)); // 雜訊壓不小
            }
        }
        imagejpeg($im, $this->dir . '/noise.jpg', 95);
        $this->assertGreaterThan(300000, filesize($this->dir . '/noise.jpg'));
        $this->assertNotSame('', \App\Support\AvatarImage::fromUploadWithFace($this->dir . '/noise.jpg'));
    }

    // 原圖壞掉：照舊是 RuntimeException（畫面說「這個檔案讀不出來」），不會被當成找臉失敗吃掉
    public function test_broken_photo_is_still_an_error(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":50}');
        file_put_contents($this->dir . '/bad.jpg', 'not an image');
        $this->expectException(\RuntimeException::class);
        \App\Support\AvatarImage::fromUploadWithFace($this->dir . '/bad.jpg');
    }

    public function test_available_only_when_the_tool_is_installed(): void
    {
        config(['loveuno.face.python' => '/no/such', 'loveuno.face.script' => '/no/such']);
        $this->assertFalse(FaceFocus::available());
        $this->faceTool('{}');
        $this->assertTrue(FaceFocus::available());
    }
}
