<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Support\Bible;
use App\Support\ProfileOptions;
use Illuminate\Console\Command;

// 舊站搬過來的最愛經句只有一整串「經文(書卷 章:節)」放在 verse_text、書卷章節是空的
// （熊叔叔 12/22 TG「沒有呈現出來經文，也沒把舊網站的資訊帶過來」）：
// 拆出書卷／章／節存進欄位，經文改用經文庫的那一節；拆不出來或經文庫沒有那節的不動
// php artisan profiles:split-legacy-verse [--dry-run]
class SplitLegacyVerse extends Command
{
    protected $signature = 'profiles:split-legacy-verse {--dry-run : 只印要改幾筆，不存}';

    protected $description = '舊站最愛經句：從經文字串拆出書卷章節';

    // 舊站書卷名跟新站不同的寫法
    public const ALIASES = ['列王記上' => '列王紀上', '列王記下' => '列王紀下'];

    // 結尾的「(書卷 章:節)」，括號、冒號全形半形都收
    private const TAIL = '/[（(]\s*([^\s()（）0-9]+)\s*(\d+)\s*[:：]\s*(\d+)\s*[)）]\s*$/u';

    public static function parse(?string $text): ?array
    {
        if ($text === null || ! preg_match(self::TAIL, $text, $m)) {
            return null;
        }
        $book = self::ALIASES[$m[1]] ?? $m[1];
        if (! in_array($book, ProfileOptions::BIBLE_BOOKS, true)) {
            return null;
        }

        return [$book, (int) $m[2], (int) $m[3]];
    }

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $done = 0;
        $unparsed = 0;
        $missing = 0;
        // 用 lazyById：一邊改 verse_book 一邊分頁，offset 分頁會跳過資料
        Profile::query()->where('verse_book', '')->whereNotNull('verse_text')->where('verse_text', '!=', '')
            ->lazyById(500, 'user_id')
            ->each(function (Profile $p) use ($dry, &$done, &$unparsed, &$missing) {
                $ref = self::parse($p->verse_text);
                if ($ref === null) {
                    $unparsed++;

                    return;
                }
                $text = Bible::verse(...$ref);
                if ($text === null) {
                    $missing++;

                    return;
                }
                $done++;
                if (! $dry) {
                    $p->forceFill(['verse_book' => $ref[0], 'verse_chapter' => $ref[1], 'verse_verse' => $ref[2], 'verse_text' => $text])->saveQuietly();
                }
            });
        $this->line(($dry ? '（乾跑）' : '') . "拆出書卷章節：{$done} 筆；拆不出來：{$unparsed} 筆；經文庫沒有那節：{$missing} 筆");

        return self::SUCCESS;
    }
}
