<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 約會留言（舊站 private_date_guestbook）。meetup_id、user_id 不在 Fillable：只由程式指定
#[Fillable(['body'])]
class MeetupMessage extends Model
{
    protected function casts(): array
    {
        return ['meetup_id' => 'integer', 'user_id' => 'integer'];
    }

    public function meetup(): BelongsTo
    {
        return $this->belongsTo(Meetup::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
