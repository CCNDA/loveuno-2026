<?php

namespace App\Rules;

use App\Support\LuEmoji;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

// 字數上限：一個愛諾園表情代碼（[lu:char-amen]）算 1 字（熊叔叔 12/23 TG 截圖：紙條回覆框 2 個表情顯示 26/1000）。
// 前端 js/emoji-picker.js 的 luLen 與字數計數用同一條規則；另外擋實際位元組（資料庫 TEXT 欄位 65535 位元組），代碼很長時不會寫爆欄位。
final class LuMax implements ValidationRule
{
    public const MAX_BYTES = 60000; // 寫日記的表單把這個數字給前端計數器（js/write-dialog.js），超過就先提示

    public function __construct(private int $max, private int $maxBytes = self::MAX_BYTES)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        if (LuEmoji::length($value) > $this->max) {
            $fail(":attribute不能超過 {$this->max} 個字（一個表情算 1 字）。");

            return;
        }
        if (strlen(LuEmoji::normalize($value)) > $this->maxBytes) {
            $fail(':attribute太長了，請分成幾次寫。');
        }
    }
}
