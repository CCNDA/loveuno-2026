<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

// 陰性驗證用（Asana 1221115760115444）：故意失敗，確認 CI 會紅、擋得住。這個分支驗完就刪，不合併。
class CiNegativeCheckTest extends TestCase
{
    public function test_ci_must_go_red(): void
    {
        $this->assertSame(1, 2, "故意失敗：CI 陰性驗證");
    }
}
