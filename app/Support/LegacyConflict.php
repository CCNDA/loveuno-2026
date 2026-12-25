<?php

namespace App\Support;

use RuntimeException;

// 回寫舊站時，舊站已經有一筆對不上的資料（內容、時間不同或不只一筆）：不猜、轉人工（legacy_outbox 直接標 failed）
// 大沈 12/22 送禮回寫退回第 1 點
class LegacyConflict extends RuntimeException
{
}
