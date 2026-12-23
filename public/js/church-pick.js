// 自我介紹「我的教會」（熊叔叔 11/6 決定 #11）：先選國家，教會名稱打字時列出名錄裡那個國家的教會。
// 挑了建議裡的教會 → 隱藏欄 church_oid 記名錄編號；自己打的名稱（名錄找不到）→ church_oid 空白，照樣存。
// 同名的教會不只一間時，建議後面加（縣市 區）分開；存檔時伺服器會把名稱換回名錄的全名。
// 2026-12-21 熊叔叔 TG「只能選一次，繼續打字就看不到了」：原本用 <datalist>，名單是打字後才從伺服器拿回來，
// Chrome 已經打開的建議框不會換成新名單 → 改成自己畫的建議清單（WAI-ARIA combobox：上下鍵選、Enter 挑、Esc 關）。
(function () {
    var input = document.getElementById('church'), oid = document.getElementById('church_oid');
    var country = document.getElementById('church_country'), box = document.getElementById('church-suggest');
    var live = document.getElementById('church-live');
    if (!input || !oid || !box || !window.fetch) { return; }
    var url = input.getAttribute('data-search'), timer = null, found = {}, asked = '', active = -1, seq = 0, composing = false;

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', 'church-suggest');
    input.setAttribute('aria-expanded', 'false');

    function items() { return box.querySelectorAll('[role="option"]'); }
    function close() {
        box.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }
    function open() {
        if (!items().length) { close(); return; }
        box.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }
    function highlight(i) {
        var list = items();
        if (!list.length) { return; }
        active = (i + list.length) % list.length;
        Array.prototype.forEach.call(list, function (el, k) { el.setAttribute('aria-selected', k === active ? 'true' : 'false'); });
        input.setAttribute('aria-activedescendant', list[active].id);
        list[active].scrollIntoView({ block: 'nearest' });
    }
    function choose(el) {
        input.value = el.getAttribute('data-value');
        sync();
        close();
        input.dispatchEvent(new Event('change', { bubbles: true })); // 自動存檔看 change
    }
    function fill(rows) {
        var count = {};
        box.textContent = '';
        found = {};
        active = -1;
        input.removeAttribute('aria-activedescendant'); // 新清單同 id 是另一間，別讓讀屏唸到（小布 12/21）
        rows.forEach(function (r) { count[r.name] = (count[r.name] || 0) + 1; });
        rows.forEach(function (r, k) {
            var v = count[r.name] > 1 && r.place ? r.name + '（' + r.place + '）' : r.name;
            var li = document.createElement('li');
            li.id = 'church-opt-' + k;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            li.setAttribute('data-value', v);
            var name = document.createElement('span');
            name.textContent = v;
            li.appendChild(name);
            if (r.place && v === r.name) {
                var place = document.createElement('span');
                place.className = 'church-suggest-place';
                place.textContent = r.place;
                li.appendChild(place);
            }
            found[v] = r.oid;
            box.appendChild(li);
        });
        if (live) { live.textContent = rows.length ? '有 ' + rows.length + ' 間教會可以選，用上下鍵挑選。' : '名錄裡找不到，可以直接用您打的名稱。'; }
        if (document.activeElement === input) { open(); }
    }
    function sync() { oid.value = found[input.value] ? String(found[input.value]) : ''; }

    function ask() {
        clearTimeout(timer);
        var q = input.value.trim();
        if (!q) { box.textContent = ''; found = {}; close(); return; }
        timer = setTimeout(function () {
            var key = (country ? country.value : '') + '|' + q;
            if (key === asked) { open(); return; }
            asked = key;
            var mine = ++seq; // 慢的舊回應不能蓋掉新的
            fetch(url + '?country=' + encodeURIComponent(country ? country.value : '') + '&q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : []; })
                .then(function (rows) { if (mine === seq) { fill(rows); sync(); } })
                .catch(function () {});
        }, 250);
    }

    // 注音／拼音選字中不查（選完字 compositionend 再查）
    input.addEventListener('compositionstart', function () { composing = true; });
    input.addEventListener('compositionend', function () { composing = false; sync(); ask(); });
    input.addEventListener('input', function () { sync(); if (!composing) { ask(); } });
    input.addEventListener('focus', function () { if (input.value.trim()) { ask(); } });
    input.addEventListener('keydown', function (e) {
        if (composing || e.isComposing) { return; }
        if (e.key === 'ArrowDown') { e.preventDefault(); if (box.hidden) { open(); } highlight(active + 1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); if (box.hidden) { open(); } highlight(active - 1); }
        else if (e.key === 'Enter' && !box.hidden && active >= 0) { e.preventDefault(); choose(items()[active]); }
        else if (e.key === 'Escape' && !box.hidden) { e.preventDefault(); close(); }
    });
    // 用 mousedown（不是 click）：click 之前輸入框會先 blur 把清單關掉
    box.addEventListener('mousedown', function (e) {
        var li = e.target.closest('[role="option"]');
        if (li) { e.preventDefault(); choose(li); }
    });
    input.addEventListener('blur', function () { setTimeout(close, 150); });
    if (country) {
        // 換國家：還在路上的舊國家請求作廢（seq++），不然回來會填進舊國家的教會（小布 12/21 審 PR #29）
        country.addEventListener('change', function () { clearTimeout(timer); seq++; box.textContent = ''; found = {}; asked = ''; oid.value = ''; close(); });
    }
})();
