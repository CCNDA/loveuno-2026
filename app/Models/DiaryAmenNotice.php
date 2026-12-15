<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 「有人為你的日記按阿們／為你禱告」的通知（頁首通知鈴）。只有 App\Support\DiaryNotify 會寫
class DiaryAmenNotice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['actor_ids' => 'array'];
    }

    public function diary(): BelongsTo
    {
        return $this->belongsTo(Diary::class);
    }
}
