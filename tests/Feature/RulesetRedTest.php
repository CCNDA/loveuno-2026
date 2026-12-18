<?php

namespace Tests\Feature;

use Tests\TestCase;

// 暫時：測分支保護擋不擋紅燈 PR（12/18），不會合併
class RulesetRedTest extends TestCase
{
    public function test_always_fails(): void
    {
        $this->assertTrue(false);
    }
}
