<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminMenu;
use Illuminate\View\View;

// 管理後台總覽：各項還沒處理幾件（熊叔叔 2026-12-02「管理介面另外做一個介面」）
class DashboardController extends Controller
{
    public function index(): View
    {
        return view('admin.dashboard', ['items' => AdminMenu::items()]);
    }
}
