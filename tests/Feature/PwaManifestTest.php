<?php

namespace Tests\Feature;

use Tests\TestCase;

// PWA 第一階段 ③ maskable 圖示（Asana 1221363941898142）：Android 加到主畫面時圖示會被裁成圓形／圓角，
// 要有 purpose=maskable、滿版底色、logo 在中間 80% 安全區內的圖，不然四角會露白邊。
class PwaManifestTest extends TestCase
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(public_path('manifest.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_manifest_has_maskable_icons_that_exist(): void
    {
        $mask = array_values(array_filter($this->manifest()['icons'], fn ($i) => ($i['purpose'] ?? 'any') === 'maskable'));
        $this->assertSame(['192x192', '512x512'], array_column($mask, 'sizes'));
        foreach ($mask as $i) {
            $file = public_path(ltrim($i['src'], '/'));
            $this->assertFileExists($file);
            [$w, $h] = getimagesize($file);
            $this->assertSame($i['sizes'], "{$w}x{$h}");
        }
    }

    public function test_any_icons_still_there(): void
    {
        $any = array_filter($this->manifest()['icons'], fn ($i) => ! isset($i['purpose']));
        $this->assertCount(2, $any); // 原本的兩張不動（桌機、iOS 用）
    }

    public function test_maskable_icon_is_full_bleed(): void
    {
        // 四個角都要是底色（不是透明、不是白），裁圓也不會露邊
        $img = imagecreatefrompng(public_path('images/app/icon-maskable-512.png'));
        foreach ([[0, 0], [511, 0], [0, 511], [511, 511]] as [$x, $y]) {
            $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
            $this->assertSame(0, $c['alpha']);
            $this->assertLessThan(245, min($c['red'], $c['green'], $c['blue']));
        }
    }
}
