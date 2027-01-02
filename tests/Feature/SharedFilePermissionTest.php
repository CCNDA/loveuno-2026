<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 正式站網站和排程是兩個帳號、同一個群組：誰先建的檔，另一個都要寫得進去
class SharedFilePermissionTest extends TestCase
{
    private string $dir;

    private int $umask;

    protected function setUp(): void
    {
        $this->umask = umask(0022); // 主機預設值；下面 setUp 啟動程式時會改成 0002
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/lu-perm-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -r ' . escapeshellarg($this->dir));
        umask($this->umask);
        parent::tearDown();
    }

    private static function mode(string $f): string
    {
        clearstatcache();

        return sprintf('%o', fileperms($f) & 0777);
    }

    public function test_log_file_is_group_writable(): void
    {
        try {
            foreach (['single', 'daily'] as $ch) {
                config(["logging.channels.$ch.path" => "{$this->dir}/$ch.log", "logging.channels.$ch.level" => 'debug']);
                Log::channel($ch)->warning('x');
            }
        } finally {
            Log::forgetChannel('single');
            Log::forgetChannel('daily');
        }
        $this->assertSame('664', self::mode("{$this->dir}/single.log"));
        $daily = glob("{$this->dir}/daily-*.log");
        $this->assertCount(1, $daily);
        $this->assertSame('664', self::mode($daily[0]));
    }

    public function test_local_disk_is_shared_within_group_only(): void
    {
        try {
            config(['filesystems.disks.local.root' => $this->dir]);
            Storage::forgetDisk('local');
            Storage::disk('local')->put('thumbs/ab/x.jpg', 'x');
            Storage::disk('local')->makeDirectory('made');
        } finally {
            Storage::forgetDisk('local');
        }
        $this->assertSame('770', self::mode("{$this->dir}/thumbs"));
        $this->assertSame('770', self::mode("{$this->dir}/thumbs/ab"));
        $this->assertSame('664', self::mode("{$this->dir}/thumbs/ab/x.jpg")); // 外層資料夾 0770，其他人進不來
        $this->assertSame('770', self::mode("{$this->dir}/made"));
    }
}
