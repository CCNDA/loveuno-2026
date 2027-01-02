<?php
// 舊站 loveuno.com h2019/emoji_lib.php 的 emoji_decode（release/1.3.33-csrf，檔案最後改動 79e391b），原樣複製給回寫測試做來回驗證；
// 只拿解碼這支、改名避免跟別的地方撞名。舊站改了這支要跟著更新。
function legacy_fixture_emoji_decode($str){
    if(!is_string($str)) return $str;
    if(!$str || $str=='undefined') return '';

    // 1) 歷史資料可能存成 \uXXXX、\\uXXXX 甚至 \\\uXXXX，先正規化成單一 \uXXXX
    $text = preg_replace('/\\\\+u([0-9a-fA-F]{4})/', '\\\\u$1', $str);

    // 2) 把 \uXXXX 解碼回真正字元；emoji 的 surrogate pair（\uD8xx\uDCxx）要成對解碼
    //    2026.12.07 儲存型 XSS 熱修：U+0000～U+007F（ASCII）一律不解、保留原字串。
    //    emoji_encode 只會把 U+2000 以上的字留成 \uXXXX，ASCII 的 \u00XX 只可能是會員自己打的；
    //    以前會被解成真的 < > " ' &，呼叫端大多直接 echo，<img onerror=...> 就變成真的標籤。
    //    不解碼（而不是轉成 &lt;）是因為有呼叫端之後還會 htmlspecialchars 或放進 textarea 再存回去，
    //    保留原字串在任何輸出位置都安全，也不會出現 &amp;lt; 或編輯後變成真的 <。
    $text = preg_replace_callback(
        '/(?:\\\\u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2})|\\\\u[0-9a-fA-F]{4}/',
        function($m){
            if(strlen($m[0]) == 6 && hexdec(substr($m[0], 2)) < 0x80) return $m[0];
            $decoded = json_decode('"' . $m[0] . '"');
            return ($decoded === null || $decoded === false) ? $m[0] : $decoded;
        },
        $text
    );

    // 3) 歷史資料另有「反斜線+已解碼字元」的殘留（如 \，、\❤\️），
    //    把緊接在非 ASCII 字元前的多餘反斜線清掉；ASCII（如 C:\utils、\n）不受影響
    $text = preg_replace('/\\\\+(?=[^\x00-\x7F])/', '', $text);

    return $text;
}
