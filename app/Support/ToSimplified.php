<?php

namespace App\Support;

// 繁體轉簡體（顯示用）。對照表是 OpenCC 1.1.9 的 TSPhrases.txt＋TSCharacters.txt（Apache-2.0，
// 放在 resources/opencc/，附 LICENSE）。先比詞、再比字：strtr 遇到多組對照時會挑最長的先換。
//
// 🔴 只轉「看的」文字，不轉表單裡的值：<textarea> 的內容、value="…"、<script>、<style> 原封不動。
//    不然在簡體模式打開「編輯個人檔案」，存檔就會把資料庫裡的繁體改成簡體。
class ToSimplified
{
    private static ?array $map = null;

    // 對照表編譯成 bootstrap/cache/opencc-t2s.php（var_export 的陣列），之後每個請求直接 require，
    // 有 opcache 就幾乎不花時間；原始的 txt 比較新就重編一次。
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        $sources = [resource_path('opencc/TSCharacters.txt'), resource_path('opencc/TSPhrases.txt')]; // 詞放後面，同一個 key 以詞為準
        $compiled = base_path('bootstrap/cache/opencc-t2s.php');
        $newest = max(array_map('filemtime', $sources));
        if (! is_file($compiled) || filemtime($compiled) < $newest) {
            $map = [];
            foreach ($sources as $file) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    [$from, $to] = explode("\t", $line, 2);
                    $map[$from] = explode(' ', $to)[0]; // 有多個候選時取第一個
                }
            }
            $tmp = $compiled . '.' . getmypid() . '.tmp';
            file_put_contents($tmp, '<?php return ' . var_export($map, true) . ';' . PHP_EOL);
            rename($tmp, $compiled); // 換檔是原子的，其他請求不會讀到寫一半的檔
            self::$map = $map;

            return $map;
        }

        return self::$map = require $compiled;
    }

    public static function text(string $s): string
    {
        return strtr($s, self::map());
    }

    // 整頁 HTML：先把不能動的區塊換成記號，轉完再放回去
    public static function html(string $html): string
    {
        $original = $html;
        $keep = [];
        // 記號＝私用區字元＋這一次隨機的字串：會員就算在內容裡打出私用區字元，也猜不到這次的記號
        $nonce = bin2hex(random_bytes(8));
        $protect = function (array $m) use (&$keep, $nonce): string {
            $key = "\u{E000}" . $nonce . '-' . count($keep) . "\u{E001}";
            $keep[$key] = $m[0];

            return $key;
        };
        foreach ([
            '#<(textarea|script|style)\b[^>]*>.*?</\1>#is',
            // 標了 data-keep-script 的（例如切換鈕上的「繁體」）不轉
            '#<(a|span)\b[^>]*\bdata-keep-script\b[^>]*>.*?</\1>#is',
            // value="…"、value='…'、value=沒引號
            '#\svalue\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i',
        ] as $re) {
            $html = preg_replace_callback($re, $protect, $html);
            if ($html === null) {
                return $original; // 正規式失敗（例如頁面太大）：寧可不轉，也不要 500
            }
        }

        $html = self::text($html);
        $html = self::uiTerms($html);

        return strtr($html, $keep);
    }

    // ── 介面用詞對照（2026-11-27 小芯；熊叔叔 11/19 TG「甲 大陸為主，加用詞對照」「甲 照這份做」，Asana 1220543504229658）
    // 只換「介面」的字，會員寫的內容（日記、自我介紹、暱稱、留言、標題…）只轉字、不改詞（「登入」不會變「登录」）。
    // 2026-12-03 照小布審查收窄範圍——寧可少換（留著臺灣用詞），也不要改到會員自己取的名字：
    //   ・自動換：<button>、<nav>、<th>、<option> 裡「標籤之間的字」，以及 placeholder 屬性
    //   ・要標 data-ui-terms 才換：其他元素（含 <label>）裡的字，還有那個標籤自己的 alt／title／aria-label
    //   ・一律不碰：沒標記的元素的 alt／title／aria-label（常直接帶暱稱、日記標題），和所有其他屬性
    //   ・data-no-ui-terms：標了這個的元素整段不改詞（字照樣轉簡體）。按鈕、導覽裡要放暱稱、標題、留言內文時，
    //     包在 <span data-no-ui-terms>…</span> 裡（例：<button>展開全文<span class="visually-hidden" data-no-ui-terms>：{{ $d->title }}</span></button>）。
    //     tests/Feature/ScriptTest.php 有跨行的守門測試，忘了包會紅。
    // 樣板裡 <label>、alt、aria-label 帶會員內容的（例：「寫給 {{ $other->name }}」）就不要標 data-ui-terms。
    // 對照表的 key 用繁體寫，執行時先轉成簡體字形（例：積點→积点），因為這一步在整頁轉簡體之後。
    public const UI_TERMS = [
        '登入' => '登录', '登出' => '退出登录', '積點' => '积分', '封鎖' => '屏蔽', '檢舉' => '举报',
        '網路' => '网络', '相簿' => '相册', '回報' => '反馈', '信箱' => '邮箱', '連結' => '链接',
        '設定' => '设置', '簡訊' => '短信', '個人檔案' => '个人资料', '選單' => '菜单', '使用者' => '用户',
        '儲存' => '保存', '伺服器' => '服务器', '訊息' => '消息', '搜尋' => '搜索', '預設' => '默认',
    ];

    private static ?array $uiMap = null;

    public static function uiMap(): array
    {
        if (self::$uiMap !== null) {
            return self::$uiMap;
        }
        $m = [];
        foreach (self::UI_TERMS as $hant => $hans) {
            $m[self::text($hant)] = $hans;
        }

        return self::$uiMap = $m;
    }

    public static function uiTerms(string $html): string
    {
        $map = self::uiMap();
        // 只換「>…<」之間的字：屬性在標籤裡面，碰不到。
        // （會員內容經過 e() 之後 > 都變成 &gt;，不會讓屬性被誤認成標籤之間的字）
        $textOnly = function (array $x) use ($map): string {
            $r = preg_replace_callback('#>[^<]+<#', fn (array $t): string => strtr($t[0], $map), $x[0]);

            return $r === null ? $x[0] : $r;
        };
        // 標了 data-ui-terms 的那個標籤：它自己的 alt／title／aria-label 也換
        $ownAttrs = function (array $x) use ($map): string {
            $r = preg_replace_callback('#\s(title|aria-label|alt)\s*=\s*"[^"]*"#i', fn (array $t): string => strtr($t[0], $map), $x[0]);

            return $r === null ? $x[0] : $r;
        };
        // 先把標了 data-no-ui-terms 的元素整段換成記號，換完用詞再放回去（記號帶這一次的隨機字串，會員猜不到）
        $keep = [];
        $nonce = bin2hex(random_bytes(8));
        $out = preg_replace_callback('#<(\w+)\b[^>]*\bdata-no-ui-terms\b[^>]*>.*?</\1>#is', function (array $x) use (&$keep, $nonce): string {
            $key = "\u{E002}" . $nonce . '-' . count($keep) . "\u{E003}";
            $keep[$key] = $x[0];

            return $key;
        }, $html);
        if ($out === null) {
            return $html; // 保護這一步失敗：整頁都不改詞（只是留著臺灣用詞），也不要冒險改到會員內容
        }
        foreach ([
            ['#<(button|nav|th|option)\b[^>]*>.*?</\1>#is', $textOnly],
            ['#<(\w+)\b[^>]*\bdata-ui-terms\b[^>]*>.*?</\1>#is', $textOnly],
            ['#<\w+\b[^>]*\bdata-ui-terms\b[^>]*>#i', $ownAttrs],
            ['#\splaceholder\s*=\s*"[^"]*"#i', fn (array $x): string => strtr($x[0], $map)],
        ] as [$re, $fn]) {
            $r = preg_replace_callback($re, $fn, $out);
            $out = $r === null ? $out : $r; // 正規式失敗就少換這一種，不要整頁壞掉
        }

        return strtr($out, $keep);
    }
}
