<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

// 愛諾園專屬表情（小雙畫、熊叔叔 12/13 定案；Asana 1221412822361407）。
// 熊叔叔 12/19 決定（TG #11 照建議）：① 內嵌小圖，跟文字同一行 ② 舊站同步過去顯示代碼即可 ③ 先做紙條。
// 存進資料庫的是代碼 [lu:char-amen]／[lu:obj-bible]（純文字，舊站與搜尋都安全），顯示時才換成小圖。
// 圖檔：public/images/emoji/{char,obj}/<名>.webp（原圖 128px PNG 縮成 56px＝28px 顯示的 2 倍）。
final class LuEmoji
{
    public const PATTERN = '/\[lu:(char|obj)-([a-z_]+)\]/';

    // 分頁 => 分類 => [檔名 => 中文名]（順序＝小雙交件清單的順序）
    public const SETS = [
        'char' => [
            '信仰' => ['amen' => '阿們', 'praying' => '禱告中', 'pray_for_you' => '為你禱告', 'hallelujah' => '哈利路亞', 'peace' => '平安', 'bible' => '聖經', 'cross' => '十字架', 'church' => '教會', 'see_you_sunday' => '主日見', 'grateful' => '感恩'],
            '問候' => ['good_morning' => '早安', 'good_night' => '晚安', 'hello' => '你好', 'thanks' => '謝謝', 'welcome' => '不客氣', 'sorry' => '對不起', 'hard_work' => '辛苦了', 'take_care' => '保重'],
            '心情' => ['happy' => '開心', 'laugh' => '哈哈大笑', 'shy' => '害羞', 'touched' => '感動流淚', 'surprised' => '驚訝', 'thinking' => '思考中', 'sad' => '小難過', 'tired' => '累了', 'excited' => '期待', 'relieved' => '放心'],
            '關心' => ['cheer' => '加油', 'hug' => '抱抱', 'pat' => '拍拍', 'awesome' => '好棒', 'support' => '支持你', 'eat_well' => '記得吃飯', 'sleep_early' => '早點睡'],
            '交友／約會' => ['heart' => '愛心', 'heartbeat' => '心動', 'date' => '約會', 'coffee' => '咖啡', 'meal_together' => '一起吃飯', 'walk' => '散步', 'flower' => '送花', 'waiting_reply' => '等你回覆'],
            '生活' => ['birthday' => '生日快樂', 'christmas' => '聖誕快樂', 'new_year' => '新年快樂', 'rainy' => '下雨', 'sunny' => '天氣好'],
        ],
        'obj' => [
            '信仰' => ['bible' => '聖經', 'cross' => '十字架', 'dove' => '鴿子', 'candle' => '蠟燭', 'church' => '教堂', 'hymnal' => '詩歌本', 'communion' => '聖餐餅杯', 'olive_branch' => '橄欖枝'],
            '心意' => ['gift' => '禮物', 'bouquet' => '花束', 'rose' => '玫瑰', 'love_letter' => '愛心信封', 'ring' => '戒指', 'balloon' => '氣球', 'heart_card' => '愛心卡片', 'star' => '星星'],
            '吃喝' => ['coffee' => '咖啡', 'milk_tea' => '奶茶', 'cake' => '蛋糕', 'bento' => '便當', 'fruit' => '水果', 'hot_soup' => '熱湯', 'cookie' => '餅乾', 'pizza' => '披薩'],
            '約會' => ['movie_ticket' => '電影票', 'umbrella' => '雨傘', 'bicycle' => '腳踏車', 'camera' => '相機', 'picnic_basket' => '野餐籃', 'ferris_wheel' => '摩天輪', 'music_note' => '音符', 'map' => '地圖'],
            '天氣季節' => ['sun' => '太陽', 'rain' => '雨', 'rainbow' => '彩虹', 'moon' => '月亮', 'snowflake' => '雪花', 'maple_leaf' => '楓葉', 'sakura' => '櫻花', 'christmas_tree' => '聖誕樹'],
            '生活' => ['phone' => '手機', 'book' => '書本', 'alarm_clock' => '鬧鐘', 'headphones' => '耳機', 'pillow' => '枕頭', 'suitcase' => '行李箱', 'notebook' => '筆記本', 'puppy' => '小狗'],
        ],
    ];

    // 物件 love_letter 小雙原名「情書」：紙條畫面不出現「情書」兩字（熊叔叔 11/6 措辭，NoteWordingAvatarTest），顯示名改「愛心信封」
    public const TABS = ['char' => '小角色', 'obj' => '物件'];

    /** 代碼 → 中文名；不認得的代碼回 null（照原字顯示，不換圖） */
    public static function label(string $set, string $name): ?string
    {
        foreach (self::SETS[$set] ?? [] as $items) {
            if (isset($items[$name])) {
                return $items[$name];
            }
        }

        return null;
    }

    public static function code(string $set, string $name): string
    {
        return "[lu:{$set}-{$name}]";
    }

    public static function src(string $set, string $name): string
    {
        return asset("images/emoji/{$set}/{$name}.webp");
    }

    /** 紙條內文顯示：先跳脫、換行，再把認得的代碼換成小圖（代碼只有 [a-z_:-]，跳脫前後一樣） */
    public static function html(?string $text): HtmlString
    {
        return new HtmlString(self::images(nl2br(e((string) $text))));
    }

    /** 日記內文、日記留言（熊叔叔 12/23 TG「甲 表情也加到日記和留言」）：先跳脫＋網址變連結（Linkify），再換表情小圖。
     *  Linkify 會在 [lu: 前把網址斷開，所以代碼不會被吃進連結裡；回傳已跳脫的 HTML 字串，呼叫端照原本用 {!! !!}／nl2br。 */
    public static function rich(?string $text): string
    {
        return self::images(Linkify::html($text));
    }

    /** 在「已經跳脫過」的 HTML 上，把認得的代碼換成小圖；不認得的照原字留著 */
    public static function images(string $escapedHtml): string
    {
        return preg_replace_callback(self::PATTERN, function ($m) {
            $label = self::label($m[1], $m[2]);
            if ($label === null) {
                return $m[0];
            }

            return '<img class="lu-emoji" src="' . e(self::src($m[1], $m[2])) . '" alt="' . e($label) . '" title="' . e($label)
                . '" width="28" height="28" loading="lazy" decoding="async">';
        }, $escapedHtml);
    }

    /** 換行統一成 \n（表單送出時瀏覽器會把 \n 變 \r\n；前端算 1 字，後端也要算 1 字）。存檔前也用這個。 */
    public static function normalize(?string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", (string) $text);
    }

    /** 字數：白名單代碼（label() 認得的）一個算 1 字，不認得的照字元數算；換行一律算 1 字。
     *  前端 js/emoji-picker.js 的 luLen 同規則（白名單＝面板上有的）；App\Rules\LuMax 用這個。 */
    public static function length(?string $text): int
    {
        return mb_strlen(preg_replace_callback(self::PATTERN, fn ($m) => self::label($m[1], $m[2]) === null ? $m[0] : '★', self::normalize($text)));
    }

    /** 日記標題（熊叔叔 12/24 TG「lutt5 1/1 前就要」：大標也能放貼圖）：先跳脫，再把認得的代碼換成小圖；單行，不換行、不變連結。
     *  屬性（alt、aria-label）、<title>、視覺隱藏文字、後台訊息這些不能放圖的地方用 plain()。 */
    public static function title(?string $text): HtmlString
    {
        return new HtmlString(self::images(e((string) $text)));
    }

    /** 純文字場合（清單摘要、標題）：代碼換成〔中文名〕 */
    public static function plain(?string $text): string
    {
        return preg_replace_callback(self::PATTERN, fn ($m) => ($l = self::label($m[1], $m[2])) === null ? $m[0] : "〔{$l}〕", (string) $text);
    }
}
