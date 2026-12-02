<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// 寫心情日記／代禱的草稿：每人每種（diary／prayer）一份，只有本人看得到，只留當天（熊叔叔 2026-12-01）。
// user_id 不在 Fillable：只能由程式指定。
#[Fillable(['kind', 'title', 'body', 'visibility', 'form_token'])]
class DiaryDraft extends Model
{
    public const KINDS = ['diary', 'prayer'];

    protected function casts(): array
    {
        return ['user_id' => 'integer'];
    }

    public static function kindOf(bool $isPrayer): string
    {
        return $isPrayer ? 'prayer' : 'diary';
    }

    // 「當天」＝應用程式時區（台北）的今天 00:00 之後存過的
    public function scopeToday(Builder $query): Builder
    {
        return $query->where('updated_at', '>=', today());
    }

    public function scopeStale(Builder $query): Builder
    {
        return $query->where('updated_at', '<', today());
    }

    public static function todayFor(User $user, string $kind): ?self
    {
        return self::query()->where('user_id', $user->id)->where('kind', $kind)->today()->first();
    }
}
