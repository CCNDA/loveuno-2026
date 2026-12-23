<?php

namespace App\Support;

// 日記內文、留言裡的網址自動變成超連結，開新分頁（熊叔叔 2026-12-12 TG「愛諾園日記可以自動加上超連結」「對了要開新視窗」）。
// 先整段跳脫（e()）再在跳脫後的字串上找網址：會員打的 < > " 都已經變成實體，產生的 <a> 是這裡唯一的 HTML。
// 只認 http:// 與 https:// 開頭；網址只吃 ASCII（中文緊接在網址後面不會被吃進去），結尾的標點留在連結外面。
// rel：noopener noreferrer（新分頁拿不到 window.opener、不帶來源網址）＋ nofollow ugc（會員內容，不替外站背書）。
class Linkify
{
    private const URL = '~https?://[A-Za-z0-9\-._\~:/?#\[\]@!$&*+,;=%()]+~';

    public static function html(?string $text): string
    {
        $escaped = e((string) $text);

        return preg_replace_callback(self::URL, function (array $m): string {
            $url = $m[0];
            $tail = '';
            // 引號、角括號（跳脫後是 &quot; &#039; &lt; &gt;）不會出現在正常網址裡：遇到就在那裡斷開
            if (preg_match('~&(?:quot|#039|lt|gt);~', $url, $q, PREG_OFFSET_CAPTURE)) {
                $tail = substr($url, $q[0][1]);
                $url = substr($url, 0, $q[0][1]);
            }
            // 愛諾園表情代碼 [lu:char-amen] 緊貼在網址後面：從 [lu: 斷開，代碼留給 LuEmoji 換圖（12/23 日記／留言加表情）
            if (($p = strpos($url, '[lu:')) !== false) {
                $tail = substr($url, $p) . $tail;
                $url = substr($url, 0, $p);
            }
            // 結尾的句點、逗號、括號等通常是句子的標點，不是網址的一部分
            while ($url !== '' && preg_match('~[.,;:!?)\]]$~', $url, $t)) {
                // 網址本身有成對括號（維基百科常見）就保留結尾的 )
                if ($t[0] === ')' && substr_count($url, '(') >= substr_count($url, ')')) {
                    break;
                }
                $url = substr($url, 0, -strlen($t[0]));
                $tail = $t[0] . $tail;
            }
            // 去掉標點後只剩 scheme（例如「http://。」）就不連
            if (! preg_match('~^https?://[A-Za-z0-9]~', $url)) {
                return $m[0];
            }

            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow ugc">' . $url
                . '<span class="visually-hidden">（開新分頁）</span></a>' . $tail;
        }, $escaped);
    }
}
