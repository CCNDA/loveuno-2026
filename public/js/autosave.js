// 即時存檔（熊叔叔 2026-11-05「沒有存檔是要做成即時存檔，這個要走 rest api 即時儲存」「要跳出訊息讓使用者知道」）
// <form data-autosave="PATCH 網址" data-autosave-groups="a b;c d">：下拉、勾選改了馬上存；文字停手 0.8 秒或離開欄位就存。
// 只送改的那一欄（同一組的一起送，例如生日的月和日）。存好跳出「已儲存」，錯了在欄位下面寫原因、也跳出訊息。
// 沒有 JS 時這支不會跑，表單照舊用存檔鈕整張送出。
(function () {
    var token = document.querySelector('meta[name="csrf-token"]');
    var toast = document.getElementById('toast');
    var toastTimer = null;
    var stored = null;
    try { stored = sessionStorage.getItem('lu-toast'); sessionStorage.removeItem('lu-toast'); } catch (e) { /* 私密視窗 */ }

    // 右下角的卡片（熊叔叔 2026-12-01：顯示大一點、像 Meta 那樣）：圓形圖示＋標題＋說明＋關閉鈕。
    // text 用「：」分成標題和說明（「已儲存：身高」→ 標題「已儲存」、說明「身高」）；字都用 textContent 放，不當 HTML。
    function showToast(text, isError, long) {
        if (!toast) { return; }
        var clean = String(text).replace(/^✓\s*/, '');
        var cut = clean.indexOf('：');
        var title = cut > 0 ? clean.slice(0, cut) : clean;
        var detail = cut > 0 ? clean.slice(cut + 1) : '';
        var icon = document.createElement('span'); icon.className = 'toast-icon'; icon.setAttribute('aria-hidden', 'true'); icon.textContent = isError ? '!' : '✓';
        var body = document.createElement('span'); body.className = 'toast-body';
        var t = document.createElement('strong'); t.className = 'toast-title'; t.textContent = title;
        var d = document.createElement('span'); d.className = 'toast-detail'; d.textContent = detail;
        body.appendChild(t); body.appendChild(d);
        var x = document.createElement('button'); x.type = 'button'; x.className = 'toast-close'; x.setAttribute('aria-label', '關閉訊息'); x.textContent = '×';
        x.addEventListener('click', function () { clearTimeout(toastTimer); toast.hidden = true; });
        toast.textContent = '';
        toast.appendChild(icon); toast.appendChild(body); toast.appendChild(x);
        toast.classList.toggle('toast-error', !!isError);
        toast.hidden = false;
        clearTimeout(toastTimer);
        // 錯誤（沒有存到）不自動消失，留到按關閉為止：資料沒存，剛好在看別處就會錯過（小布 2026-12-02 審查）
        toast.setAttribute('data-sticky', isError ? '1' : '0');
        if (!isError) { toastTimer = setTimeout(function () { toast.hidden = true; }, long ? 8000 : 4000); }
    }
    // 滑鼠停在卡片上、或焦點在關閉鈕上時不要自己消失
    if (toast) {
        toast.addEventListener('mouseenter', function () { clearTimeout(toastTimer); });
        toast.addEventListener('focusin', function () { clearTimeout(toastTimer); });
        var rearm = function () { clearTimeout(toastTimer); if (toast.getAttribute('data-sticky') !== '1') { toastTimer = setTimeout(function () { toast.hidden = true; }, 2500); } };
        toast.addEventListener('mouseleave', rearm);
        // 鍵盤 Tab 到關閉鈕再離開：重新計時，不然卡片會一直掛著
        toast.addEventListener('focusout', rearm);
    }

    if (stored) { setTimeout(function () { showToast(stored); }, 50); } // 換字體、語言後重新整理，訊息接著跳

    Array.prototype.forEach.call(document.querySelectorAll('form[data-autosave]'), function (form) {
        var url = form.getAttribute('data-autosave');
        var groups = (form.getAttribute('data-autosave-groups') || '').split(';').map(function (g) { return g.trim().split(/\s+/).filter(Boolean); });
        var timers = {}, lastSaved = {}, busy = {}, again = {};
        // data-autosave-keep-submit：這張表單的送出鈕是「發佈」（寫心情日記的草稿），不能藏
        if (!form.hasAttribute('data-autosave-keep-submit')) { form.classList.add('is-autosaving'); } // CSS 把存檔鈕藏起來
        var savedWord = form.getAttribute('data-autosave-saved') || '已儲存';
        // 寫長文用（寫日記的草稿；熊叔叔 2026-12-05「儲存太頻繁，跳出的訊息會干擾」）：
        //   data-autosave-delay="毫秒"：停手多久才存（預設 0.8 秒）
        //   data-autosave-quiet="某個元素的 id"：存好不跳右下角卡片，只在那個元素寫一行「已儲存草稿 07:05」；存失敗照樣跳訊息
        var delay = parseInt(form.getAttribute('data-autosave-delay'), 10);
        if (!(delay >= 300 && delay <= 60000)) { delay = 800; }
        var quietEl = form.hasAttribute('data-autosave-quiet') ? document.getElementById(form.getAttribute('data-autosave-quiet')) : null;
        var stopped = false; // 按了送出（發佈）之後不再自動存，免得發佈完又多出一份草稿
        form.addEventListener('submit', function () { stopped = true; Object.keys(timers).forEach(function (k) { clearTimeout(timers[k]); }); });

        function baseName(el) { return el.name.replace(/\[\]$/, ''); }
        function groupOf(name) {
            for (var i = 0; i < groups.length; i++) { if (groups[i].indexOf(name) >= 0) { return groups[i]; } }
            return [name];
        }
        function valueOf(name) {
            var els = form.querySelectorAll('[name="' + name + '"], [name="' + name + '[]"]');
            if (!els.length) { return undefined; }
            var first = els[0];
            if (first.name.slice(-2) === '[]') { // 多選：沒勾任何一個就送空陣列
                return Array.prototype.filter.call(els, function (e) { return e.checked; }).map(function (e) { return e.value; });
            }
            if (first.type === 'checkbox') { return first.checked; }
            if (first.type === 'radio') {
                var on = Array.prototype.filter.call(els, function (e) { return e.checked; })[0];
                return on ? on.value : '';
            }
            return first.value;
        }
        function labelOf(name) {
            var el = form.querySelector('[name="' + name + '"], [name="' + name + '[]"]');
            if (!el) { return name; }
            if (el.type === 'hidden') { return ''; } // 隱藏欄（例 church_oid）不列進「已儲存」提示（小布 12/21）
            var fs = el.closest('fieldset');
            var lab = el.id ? form.querySelector('label[for="' + el.id + '"]') : null;
            var grouped = el.name.slice(-2) === '[]' || el.type === 'radio'; // 多選、單選用整組的標題（封面選項的 label 只有圖）
            var text = (grouped && fs && fs.querySelector('legend')) ? fs.querySelector('legend').textContent : (lab ? lab.textContent : name);
            return text.replace(/（.*?）|\(.*?\)/g, '').trim();
        }
        function fieldBox(name) {
            var el = form.querySelector('[name="' + name + '"], [name="' + name + '[]"]');
            return el ? (el.closest('fieldset') || el.closest('.field') || el.parentNode) : null;
        }
        function setError(name, msg) {
            var box = fieldBox(name);
            if (!box) { return; }
            var id = 'autosave-' + name + '-error';
            var p = document.getElementById(id);
            var inputs = form.querySelectorAll('[name="' + name + '"], [name="' + name + '[]"]');
            if (!msg) {
                if (p) { p.remove(); }
                Array.prototype.forEach.call(inputs, function (e) { e.removeAttribute('aria-invalid'); });
                return;
            }
            if (!p) { p = document.createElement('p'); p.id = id; p.className = 'field-error'; box.appendChild(p); }
            p.textContent = msg;
            Array.prototype.forEach.call(inputs, function (e) {
                e.setAttribute('aria-invalid', 'true');
                var d = (e.getAttribute('aria-describedby') || '').split(' ').filter(Boolean);
                if (d.indexOf(id) < 0) { d.push(id); e.setAttribute('aria-describedby', d.join(' ')); }
            });
        }

        function allNames() {
            var seen = [];
            Array.prototype.forEach.call(form.elements, function (e) {
                if (!e.name || e.name === '_token' || e.name === '_method') { return; }
                var n = baseName(e);
                if (seen.indexOf(n) < 0) { seen.push(n); }
            });
            return seen;
        }
        var whole = form.hasAttribute('data-autosave-whole'); // 整張一起送（設定、交友條件：欄位少、彼此有關）

        function save(name) {
            if (stopped) { return; }
            var names = whole ? allNames() : groupOf(name), body = {};
            // 同一組排隊（小鹿 11/6）：上一筆還沒回來就先記著，回來後再拿「當下最新的值」送一次，不會舊的蓋掉新的
            var qkey = names.join(' ');
            if (busy[qkey]) { again[qkey] = name; return; }
            names.forEach(function (n) { var v = valueOf(n); if (v !== undefined) { body[n] = v; } });
            // data-autosave-together：這一組要嘛全填、要嘛全空才存（例如經文的書卷、章、節，填到一半不要跳錯誤）
            var together = (form.getAttribute('data-autosave-together') || '').split(/\s+/).filter(Boolean);
            if (together.indexOf(names[0]) >= 0) {
                var filled = names.filter(function (n) { var v = body[n]; return v !== undefined && v !== '' && v !== null; }).length;
                if (filled > 0 && filled < names.length) { return; }
            }
            var key = names.join(' '), sent = JSON.stringify(body);
            // 停手存過、離開欄位又觸發一次：內容一樣就不再送。
            // 改錯跳紅字後又改回已存好的值，也會走到這裡：伺服器上就是這個值，紅字要清掉（小雙 12/23 PR #34 附記）
            if (lastSaved[key] === sent) {
                names.forEach(function (n) { setError(n, ''); });
                // 422 跳的「沒有存到」提示不會自己收：整張表單都沒有紅字了才收，別組欄位的失敗提示要留著（小布 12/23 審 3680fec）
                if (toast && toast.getAttribute('data-sticky') === '1' && !form.querySelector('[aria-invalid="true"]')) { toast.hidden = true; }
                return;
            }
            busy[key] = true;
            function next() {
                busy[key] = false;
                if (again[key]) { var n = again[key]; again[key] = null; save(n); }
            }
            fetch(url, {
                method: 'PATCH', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '' },
                body: JSON.stringify(body)
            }).then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, j: j }; });
            }).then(function (res) {
                if (res.ok) { lastSaved[key] = sent; } // 先記下伺服器現在的值（小鹿 11/6：改回原值時才不會被當成「一樣」而不送）
                else if (res.status !== 422) { delete lastSaved[key]; } // 伺服器狀態不明（419、500…）：下次一定重送
                if (again[key]) { return; } // 這筆回來前又改了：提示不顯示，最後的 next() 會送最新的
                if (res.ok) {
                    names.forEach(function (n) { setError(n, ''); });
                    var msg = '✓ ' + savedWord + '：' + (whole ? labelOf(name) : names.map(labelOf).filter(Boolean).join('、'));
                    if (res.j.note) { msg += '　' + res.j.note; }
                    if (typeof res.j.redirect === 'string' && res.j.redirect) { // 個人資料填齊、帳號剛開通：轉到首頁顯示歡迎（2026-12-21）
                        var to = null;
                        try { to = new URL(res.j.redirect, location.href); } catch (e) { to = null; } // 不合法網址就不轉
                        if (to && to.origin === location.origin && (to.protocol === 'https:' || to.protocol === 'http:')) {
                            location.href = to.href;
                            return;
                        }
                    }
                    if (res.j.reload) {
                        try { sessionStorage.setItem('lu-toast', msg); } catch (e) { /* 存不了就算了 */ }
                        location.reload();
                        return;
                    }
                    if (quietEl && !res.j.note) {
                        var now = new Date();
                        quietEl.textContent = savedWord + ' ' + ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2);
                        quietEl.hidden = false;
                        if (toast && toast.getAttribute('data-sticky') === '1') { toast.hidden = true; } // 之前「沒有存到」的訊息還掛著：這次存到了就收掉
                        return;
                    }
                    showToast(msg, false, !!res.j.note);
                    return;
                }
                if (res.status === 422 && res.j.errors) {
                    var msgs = [];
                    names.forEach(function (n) {
                        var errs = res.j.errors[n] || res.j.errors[n + '.0'] || null;
                        setError(n, errs ? errs[0] : '');
                        if (errs) { msgs.push(errs[0]); }
                    });
                    showToast('沒有存到：' + (msgs[0] || '請檢查欄位'), true);
                    return;
                }
                showToast(res.status === 419 ? '登入逾時了，請重新整理頁面再改。' : '沒有存到，網路可能斷了，請再試一次。', true);
            }).catch(function () {
                delete lastSaved[key];
                if (!again[key]) { showToast('沒有存到，網路可能斷了，請再試一次。', true); }
            }).then(next);
        }

        form.addEventListener('change', function (e) {
            if (!e.target.name) { return; }
            var n = baseName(e.target);
            clearTimeout(timers[n]);
            save(n);
        });
        form.addEventListener('input', function (e) {
            var t = e.target;
            if (!t.name || !/^(text|tel|email|number|search|url)$|^textarea$/i.test(t.type || t.tagName)) { return; }
            var n = baseName(t);
            clearTimeout(timers[n]);
            timers[n] = setTimeout(function () { save(n); }, delay);
        });
    });
})();
