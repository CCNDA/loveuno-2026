// 阿們／為你禱告：按了當場更新按鈕和人數，不重整頁面（熊叔叔 2026-12-02「心情日記牆點下阿門應該即時更新不是送出重整頁面」）。
// 表單 data-pray-inline（diaries/partials/interact）。事件委派，往下拉接上來的卡片也有效。
// 請求帶 want=on／off（照按下去當時的狀態算），伺服器照它設定，所以重送也不會被切回去。
// 失敗（斷線、登入過期、按太快被擋）就重新載入這一頁，讓伺服器顯示真實狀態；不再自動重送（小布 2026-12-02 審查：
// 伺服器已經寫入、回應才失敗時，重送會把剛按的切回去）。
(function () {
    if (!window.fetch || !window.FormData) { return; }
    var live = null;
    function say(text) {
        if (!live) {
            live = document.createElement('p');
            live.className = 'visually-hidden';
            live.setAttribute('role', 'status');
            live.setAttribute('aria-live', 'polite');
            document.body.appendChild(live);
        }
        live.textContent = '';
        window.setTimeout(function () { live.textContent = text; }, 50);
    }
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.matches || !form.matches('form[data-pray-inline]')) { return; }
        var btn = form.querySelector('button[type="submit"]');
        var count = form.querySelector('[data-pray-count]');
        if (!btn || !count) { return; }
        e.preventDefault();
        if (form.getAttribute('data-busy') === '1') { return; } // 連按：等上一次回來
        form.setAttribute('data-busy', '1');
        btn.setAttribute('aria-busy', 'true');
        fetch(form.action, {
            method: 'POST',
            body: (function () { var fd = new FormData(form); fd.set('want', btn.getAttribute('aria-pressed') === 'true' ? 'off' : 'on'); return fd; })(),
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (r) {
            if (!r.ok) { throw new Error('http ' + r.status); }
            return r.json();
        }).then(function (d) {
            btn.classList.toggle('is-on', !!d.on);
            btn.setAttribute('aria-pressed', d.on ? 'true' : 'false');
            count.textContent = String(d.count);
            if (d.message) { say(d.message); }
            form.removeAttribute('data-busy');
            btn.removeAttribute('aria-busy');
        }).catch(function () {
            form.removeAttribute('data-busy');
            btn.removeAttribute('aria-busy');
            window.location.reload();
        });
    });
})();
