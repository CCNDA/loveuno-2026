// 最愛經文：選書卷、填章節就去 /bible/verse 查和合本，帶到下面（熊叔叔 11/5「聖經要自己帶出來」）
(function () {
    var out = document.getElementById('verse-preview');
    if (!out) { return; }
    var book = document.getElementById('verse_book'), ch = document.getElementById('verse_chapter'), vs = document.getElementById('verse_verse');
    var timer = null;
    function look() {
        if (!book.value || !ch.value || !vs.value) { out.textContent = '選好書卷、章、節，這裡會帶出經文。'; out.hidden = false; return; }
        var q = '?book=' + encodeURIComponent(book.value) + '&chapter=' + encodeURIComponent(ch.value) + '&verse=' + encodeURIComponent(vs.value);
        fetch(out.getAttribute('data-url') + q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; }); })
            .then(function (res) {
                // 查不到那一節（404）：錯誤訊息由自動儲存的欄位錯誤顯示（伺服器同一句），這裡收起來，免得印兩次（熊叔叔 12/22 截圖）
                // 其他失敗（429 太頻繁、419、500…）照樣顯示，不要整個不見（小雙 12/23）
                out.hidden = res.status === 404;
                if (res.ok) { out.textContent = res.j.text; } else if (res.status !== 404) { out.textContent = '經文暫時查不到，請稍後再試。'; }
            })
            .catch(function () { out.hidden = false; out.textContent = '經文暫時查不到，請稍後再試。'; });
    }
    [book, ch, vs].forEach(function (el) {
        el.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(look, 400); });
        el.addEventListener('change', look);
    });
})();
