<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    // 假的找臉程式：把收到的圖留一份，再印 $json
    private function faceTool(string $json, int $exit = 0): void
    {
        file_put_contents($this->dir . '/face.sh', "cp \"\$1\" {$this->dir}/seen.jpg\necho '{$json}'\nexit {$exit}\n");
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

    public function test_temp_file_is_removed(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":50}');
        $before = glob(sys_get_temp_dir() . '/face??????');
        $this->upload($this->photo(600, 900, 300, 450, 50));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/face??????'));
    }

    // 暫存資料夾不能寫（暫存空間滿也一樣）：退回預設位置，不可以變成上傳失敗。
    // 暫存資料夾的位置 PHP 一啟動就定了，這裡另開一個 PHP 來跑，把它指到不能寫的 /proc（小鹿 2027-01-01）
    public function test_unwritable_temp_folder_falls_back_to_default_crop(): void
    {
        $this->faceTool('{"faces":1,"x":50,"y":90}');
        $this->photo(600, 1200, 300, 150, 50);
        file_put_contents($this->dir . '/run.php', '<?php
            require ' . var_export(base_path('vendor/autoload.php'), true) . ';
            $app = require ' . var_export(base_path('bootstrap/app.php'), true) . ';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(["loveuno.face.python" => $argv[2], "loveuno.face.script" => $argv[3], "logging.default" => "null"]);
            try { echo sys_get_temp_dir(), " ", md5(App\Support\AvatarImage::fromUploadWithFace($argv[1])); }
            catch (Throwable $e) { echo "例外 ", get_class($e), " ", $e->getMessage(); }');
        $run = function (string $tmp, string $py, string $file = 'up.jpg'): string {
            $p = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'sys_temp_dir=' . $tmp, $this->dir . '/run.php', $this->dir . '/' . $file, $py, $this->dir . '/face.sh'], null, ['TMPDIR' => $tmp]);
            $p->run();

            return trim($p->getOutput());
        };
        $default = str_replace($this->dir, '', $run($this->dir, '/no/such'));
        $found = str_replace($this->dir, '', $run($this->dir, '/bin/sh'));
        $this->assertMatchesRegularExpression('/^ [0-9a-f]{32}$/', $default);
        $this->assertNotSame($default, $found, '對照：暫存能寫時真的有照臉的位置裁');
        $this->assertSame('/proc' . $default, $run('/proc', '/bin/sh'));

        // 原圖壞掉：照舊是 RuntimeException（畫面說「這個檔案讀不出來」），不會被當成找臉失敗吃掉
        file_put_contents($this->dir . '/bad.jpg', 'not an image');
        $this->assertStringStartsWith($this->dir . ' 例外 RuntimeException', $run($this->dir, '/bin/sh', 'bad.jpg'));
    }

    public function test_available_only_when_the_tool_is_installed(): void
    {
        config(['loveuno.face.python' => '/no/such', 'loveuno.face.script' => '/no/such']);
        $this->assertFalse(\App\Support\FaceFocus::available());
        $this->faceTool('{}');
        $this->assertTrue(\App\Support\FaceFocus::available());
    }
}
