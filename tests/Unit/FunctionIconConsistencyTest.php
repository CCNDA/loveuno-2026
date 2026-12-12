<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

// 熊叔叔 2026-12-12 TG「需要統一功能圖示，避免不同功能不同圖示」→ 甲「全部統一成圓底白線款」：
// 前台的修改、刪除、檢舉、封鎖、解除關係、寫，一律用 images/brand/<功能>-badge.svg；不再用線條款 partials.icon 或頁面裡自己畫的 <svg>
// （後台 admin/ 不在這次範圍；返回 back、完成提示 check 不是功能鈕）
class FunctionIconConsistencyTest extends TestCase
{
    public function test_front_pages_use_badge_icons_for_actions(): void
    {
        $root = dirname(__DIR__, 2) . "/resources/views";
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($root) + 1);
            if (! str_ends_with($rel, ".blade.php") || str_starts_with($rel, "admin/") || $rel === "partials/icon.blade.php") {
                continue;
            }
            $s = file_get_contents($f->getPathname());
            if (preg_match_all("/partials\.icon\x27, \[\x27name\x27 => \x27(edit|trash|flag|gear)\x27/", $s, $m)) {
                $bad[] = "{$rel}：partials.icon " . implode(",", $m[1]);
            }
            // 操作列表、收件匣刪除鈕裡不再自己畫 svg
            if (preg_match("#<(ul class=\"rel-actions[^\"]*\"|button[^>]*class=\"letters-del\")[^>]*>(?:(?!</ul>|</button>).)*<svg#s", $s)) {
                $bad[] = "{$rel}：操作鈕裡有自己畫的 <svg>";
            }
        }
        $this->assertSame([], $bad);
        foreach (["edit", "trash", "flag", "block", "unfriend", "write", "gear"] as $n) {
            $this->assertFileExists(dirname(__DIR__, 2) . "/public/images/brand/{$n}-badge.svg");
        }
    }
}
