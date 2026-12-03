<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

// 系統信的署名全站只有一種（熊叔叔 2026-12-03 選甲：統一成祝福語；小霏 11/15 校對發現有兩種。Asana 1220544474030898）
class MailSalutationTest extends TestCase
{
    public const SALUTATION = '愛諾園祝您平安、喜樂！';

    public function test_every_salutation_in_app_is_the_same_one(): void
    {
        $found = [];
        foreach (File::allFiles(app_path()) as $f) {
            if (preg_match_all('/->salutation\(\s*([\'"])(.*?)\1\s*\)/su', $f->getContents(), $m)) {
                foreach ($m[2] as $s) {
                    $found[] = $f->getRelativePathname() . '｜' . $s;
                }
            }
        }
        $this->assertGreaterThanOrEqual(8, count($found), '應該掃得到至少 8 處署名（掃不到表示這個測試壞了）');
        $other = array_values(array_filter($found, fn ($x) => ! str_ends_with($x, '｜' . self::SALUTATION)));
        $this->assertSame([], $other, '這些地方的署名不是統一的那一句');
    }

    public function test_reset_password_and_verify_mails_use_it(): void
    {
        $u = \App\Models\User::factory()->make(['id' => 1, 'email' => 'demo@example.org']);
        $reset = (new \Illuminate\Auth\Notifications\ResetPassword('tok'))->toMail($u);
        $verify = (new \Illuminate\Auth\Notifications\VerifyEmail)->toMail($u);
        $this->assertSame(self::SALUTATION, $reset->salutation);
        $this->assertSame(self::SALUTATION, $verify->salutation);
    }
}
