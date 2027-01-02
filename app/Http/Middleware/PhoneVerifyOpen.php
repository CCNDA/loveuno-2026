<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// 手機認證的開關（config loveuno.phone_verify_open）。關掉時不收號碼、不收認證碼、後台也不能手動通過，
// 會員看到說明頁。已經認證好的會員照常使用。獨立一支，退回舊版時可以直接疊上去。
class PhoneVerifyOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('loveuno.phone_verify_open', true)) {
            return $next($request);
        }
        if ($request->routeIs('admin.*')) {
            return redirect()->route('admin.members.show', $request->route('user'))->with('status', '手機認證暫停中，現在不能手動通過，他的資料沒有更動。');
        }
        if (! $request->isMethod('GET')) {
            return redirect()->route('phone.notice');
        }

        return response()->view('auth.phone-closed', ['contact' => config('loveuno.contact_email'), 'memberNo' => $request->user()->legacy_id ?: $request->user()->id]);
    }
}
