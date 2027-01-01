<?php

namespace App\Support;

use App\Http\Controllers\PhotoController;
use App\Models\ContactMessage;
use App\Models\Feedback;
use App\Models\LoveStory;
use App\Models\Profile;
use App\Models\Report;
use App\Models\Verification;

// 管理後台的選單項目和「還沒處理幾件」（管理選單、/admin 總覽、會員站選單上的入口共用）。
// 熊叔叔 2026-12-02「管理介面另外做一個介面」；項目和順序照原本側邊選單「管理」那一段。
class AdminMenu
{
    // todo：要人處理的項目一律給數字（沒有就是 0，畫面照樣寫 0）；null＝這一項本來就沒有要處理的事，畫面不寫數字。
    // 熊叔叔 2027-01-01「要顯示數字吧，不然我怎麼知道哪些要處理」：之前照片、來信寫死成 0，有照片在等也看不出來。
    /** @return list<array{route:string,label:string,todo:?int,unit:string,desc:string}> */
    public static function items(): array
    {
        return [
            ['route' => 'admin.members', 'label' => '會員管理', 'todo' => null, 'unit' => '', 'desc' => '搜尋會員、停用／恢復、調整愛積點'],
            ['route' => 'admin.feedback', 'label' => '回報', 'todo' => Feedback::where('status', 'open')->count(), 'unit' => '則還沒處理', 'desc' => '會員送來的問題與建議'],
            ['route' => 'admin.photos', 'label' => '審核照片', 'todo' => self::pendingPhotos(), 'unit' => '張待審核', 'desc' => '會員換的大頭照'],
            ['route' => 'admin.contacts', 'label' => '來信', 'todo' => ContactMessage::whereNull('handled_at')->count(), 'unit' => '封還沒處理', 'desc' => '聯絡我們送來的內容'],
            ['route' => 'admin.news', 'label' => '公告', 'todo' => null, 'unit' => '', 'desc' => '新增、修改站上公告'],
            ['route' => 'admin.meetups', 'label' => '約會紀錄', 'todo' => null, 'unit' => '', 'desc' => '所有約會邀請（只能看）'],
            ['route' => 'admin.love-stories', 'label' => '愛的見證審核', 'todo' => LoveStory::where('status', 'pending')->count(), 'unit' => '篇待審核', 'desc' => '會員投稿的見證'],
            ['route' => 'admin.verifications', 'label' => '審核認證', 'todo' => Verification::where('status', 'pending')->count(), 'unit' => '件待審核', 'desc' => '身分認證申請'],
            ['route' => 'admin.content', 'label' => '內容管理', 'todo' => null, 'unit' => '', 'desc' => '隱藏、恢復、刪除日記、代禱、留言'],
            ['route' => 'admin.stats', 'label' => '現況統計', 'todo' => null, 'unit' => '', 'desc' => '會員與互動的數字、說明和經營提醒'],
            ['route' => 'admin.reports', 'label' => '檢舉', 'todo' => Report::where('status', 'open')->count(), 'unit' => '件還沒處理', 'desc' => '會員檢舉的內容'],
        ];
    }

    // 跟審核照片頁（PhotoReviewController::index）算法一樣
    private static function pendingPhotos(): int
    {
        return array_sum(array_map(fn ($kind) => Profile::where($kind . '_status', 'pending')->count(), array_keys(PhotoController::KINDS)));
    }

    public static function todoTotal(): int
    {
        return (int) array_sum(array_column(self::items(), 'todo'));
    }
}
