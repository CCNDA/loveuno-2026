<?php

namespace Tests\Feature;

use App\Support\MaintUntil;
use Carbon\CarbonImmutable;
use Tests\TestCase;

// 維護頁顯示預計開放時間（Asana 1221801241608096）
class MaintUntilTest extends TestCase
{
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-01-01T01:00:00Z'); // 台北 09:00
    }

    public function test_label_converts_to_taipei_time(): void
    {
        $this->assertSame('1 月 1 日（週五）15:00', MaintUntil::label('2027-01-01T15:00:00+08:00', $this->now()));
        $this->assertSame('1 月 1 日（週五）15:00', MaintUntil::label('2027-01-01T07:00:00Z', $this->now()));
        $this->assertSame('1 月 1 日（週五）15:30', MaintUntil::label('2027-01-01T15:30+0800', $this->now()));
    }

    public function test_hidden_when_unset_invalid_without_timezone_or_past(): void
    {
        foreach ([null, '', '   ', 'tomorrow', '2027-01-01 15:00', '2027-01-01T15:00:00', '2027-02-30T15:00:00+08:00',
            '2027-01-01T25:00:00+08:00', '2027-01-01T15:00:00+08:00<script>', '2027-01-01T08:00:00+08:00',
            '2027-01-01T10:60:00+08:00', '2027-01-01T10:59:60+08:00', '2027-01-01T24:00:00+08:00'] as $raw) {
            config(['loveuno.maint_until' => $raw]);
            $this->assertNull(MaintUntil::label(null, $this->now()), var_export($raw, true));
        }
        config(['loveuno.maint_until' => ['2027-01-01T15:00:00+08:00']]);
        $this->assertNull(MaintUntil::label(null, $this->now()));
    }

    public function test_config_reads_env_key(): void
    {
        $_ENV['LOVEUNO_MAINT_UNTIL'] = $_SERVER['LOVEUNO_MAINT_UNTIL'] = '2099-01-01T15:00:00+08:00';
        try {
            $cfg = require base_path('config/loveuno.php');
            $this->assertSame('2099-01-01T15:00:00+08:00', $cfg['maint_until'] ?? null);
        } finally {
            unset($_ENV['LOVEUNO_MAINT_UNTIL'], $_SERVER['LOVEUNO_MAINT_UNTIL']);
        }
        $cfg = require base_path('config/loveuno.php');
        $this->assertNull($cfg['maint_until'] ?? null);
    }

    public function test_page_shows_time_and_keeps_marker(): void
    {
        config(['loveuno.maint_until' => '2099-01-01T15:00:00+08:00']);
        $html = view('errors.503')->render();
        $this->assertStringContainsString('Under Construction', $html);
        $this->assertStringContainsString('預計 <time datetime="2099-01-01T15:00:00+08:00">1 月 1 日（週四）15:00</time> 重新開放', $html);
    }

    public function test_page_without_setting_has_no_time_line(): void
    {
        config(['loveuno.maint_until' => null]);
        $html = view('errors.503')->render();
        $this->assertStringContainsString('Under Construction', $html);
        $this->assertStringNotContainsString('maint-until', $html);
        $this->assertStringNotContainsString('重新開放', $html);
    }

    public function test_real_maintenance_mode_response_shows_time(): void
    {
        config(['loveuno.maint_until' => '2099-01-01T15:00:00+08:00']);
        $this->app->maintenanceMode()->activate(['secret' => null, 'status' => 503, 'retry' => null, 'refresh' => null, 'redirect' => null, 'template' => null, 'except' => []]);
        try {
            $res = $this->get('/');
            $res->assertStatus(503);
            $res->assertSee('Under Construction');
            $res->assertSee('1 月 1 日（週四）15:00', false);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
    }
}
