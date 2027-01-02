<?php

use App\Support\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 2.5.0 起有些國碼會拿掉國內字頭再存（+1 的 12025550123 → 2025550123）。以前存的也換成一樣的寫法，
// 不然同一支手機查不出重複。換過去會跟別的帳號撞號的：整個停下、一筆都不改，先由人處理那兩個帳號。
// 2027-01-02 正式站只讀查過：要換的 0 筆、撞號 0 組；這一支是保險（查完到上線之間可能又有人填）。
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $rows = DB::table('users')->where(fn ($q) => $q->where('phone', 'like', '+%')->orWhere('phone_pending', 'like', '+%'))
                ->orderBy('id')->lockForUpdate()->get(['id', 'phone', 'phone_pending']);
            $clash = [];
            foreach ($rows as $r) {
                $set = [];
                foreach (['phone', 'phone_pending'] as $col) {
                    if ($r->$col !== null && ($new = Phone::canonical($r->$col)) !== $r->$col) {
                        $set[$col] = $new;
                    }
                }
                if (isset($set['phone']) && $other = DB::table('users')->where('phone', $set['phone'])->where('id', '<>', $r->id)->value('id')) {
                    $clash[] = $r->id . ' 和 ' . $other;
                } elseif ($set) {
                    DB::table('users')->where('id', $r->id)->update($set);
                }
            }
            if ($clash) {
                throw new RuntimeException('有 ' . count($clash) . ' 組會員的手機換成新寫法以後是同一支（會員編號 ' . implode('、', $clash) . '），先處理這些帳號再跑。');
            }
        });
    }

    public function down(): void
    {
        // 換過的是同一支手機的標準寫法，舊版也認得，不用換回去
    }
};
