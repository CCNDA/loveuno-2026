<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 管理員對會員的內部備註（會員看不到）：一則一則累加，寫了就不能改（熊叔叔 12/19 選甲；Asana 1221672018784145）
class AdminMemberNote extends Model
{
    public const UPDATED_AT = null;

    public const MAX = 1000;

    protected $fillable = ['user_id', 'admin_id', 'body'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    // 寫了就不能改：已存在的那筆再 save() 直接擋（只允許新增）
    // 🔴 這道擋只管 Eloquent 模型事件：不要用 query builder（AdminMemberNote::where(...)->update()／->delete()、
    //    DB::table('admin_member_notes')）批次改刪，會繞過去（小布 12/19 審查）
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('內部備註只能新增，不能修改。'));
        static::deleting(fn () => throw new \LogicException('內部備註只能新增，不能刪除。'));
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
