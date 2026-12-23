<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SiteStats;
use Illuminate\View\View;

// 後台現況統計：全部數字＋說明＋經營提醒（熊叔叔 2026-12-20「後台要顯示說明和經營提醒」；Asana 1221684498503589）
class StatsController extends Controller
{
    public function index(): View
    {
        return view('admin.stats', ['s' => SiteStats::latest()]);
    }
}
