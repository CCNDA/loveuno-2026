// 寫心情日記：字數（標題 0/150、內文 0/10000），首頁 ✏️ 跳出對話框（<dialog>，Esc 關、焦點回原按鈕由瀏覽器處理）
(function () {
    // 字數：一個愛諾園表情代碼算 1 字（js/emoji-picker.js 的 luLen；emoji-picker.js 比較晚載入，所以用的時候才查）
    function luLen(v) { return window.luLen ? window.luLen(v) : Array.from(v).length; }
    // 位元組上限（後端 App\Rules\LuMax 的 60000）：表情代碼、標點很多時字數沒到也可能超過，
    // 計數器旁邊直接寫出來，不要等到發佈或自動存草稿被擋才知道（小布 12/23 複審第 4 項）
    function count(el) {
        var out = document.getElementById(el.id + '-count');
        if (!out) { return; }
        out.querySelector('span').textContent = luLen(el.value);
        var maxBytes = parseInt(el.getAttribute('data-max-bytes'), 10);
        if (!(maxBytes > 0) || typeof TextEncoder !== 'function') { return; }
        var over = new TextEncoder().encode(el.value.replace(/\r\n?/g, '\n')).length > maxBytes;
        var warn = document.getElementById(el.id + '-bytes');
        if (!warn && over) {
            warn = document.createElement('p');
            warn.id = el.id + '-bytes';
            warn.className = 'field-error';
            warn.setAttribute('role', 'status');
            warn.textContent = el.getAttribute('data-max-bytes-msg') || '';
            out.parentNode.insertBefore(warn, out.nextSibling);
        }
        if (warn) { warn.hidden = !over; }
        out.classList.toggle('is-over', over);
        // 只改原欄位；表情編輯框會自己鏡過去（js/emoji-picker.js）。aria-invalid 只收自己加的，自動存 422 加的留給 autosave.js 收
        var d = (el.getAttribute('aria-describedby') || '').split(' ').filter(function (x) { return x && x !== el.id + '-bytes'; });
        if (over) { d.push(el.id + '-bytes'); el.setAttribute('aria-invalid', 'true'); } else if (el.hasAttribute('data-bytes-invalid') && !document.getElementById('autosave-' + el.name + '-error')) { el.removeAttribute('aria-invalid'); }
        el.toggleAttribute('data-bytes-invalid', over);
        if (d.length) { el.setAttribute('aria-describedby', d.join(' ')); } else { el.removeAttribute('aria-describedby'); }
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-count]'), function (el) {
        if (!document.getElementById(el.id + '-count')) { return; }
        el.addEventListener('input', function () { count(el); });
        if (el.hasAttribute('data-max-bytes')) { count(el); } // 送出被擋回來（old 值）時一進頁面就看得到
    });
    var dlg = document.getElementById('write-dialog');
    if (!dlg || typeof dlg.showModal !== 'function') { return; } // 沒有 <dialog> 的舊瀏覽器：連結照舊到寫心情日記頁
    var opener = null;
    // 草稿（熊叔叔 2026-12-01）：打開對話框時，標題和內文都還是空的，就帶入這一種今天存的草稿（伺服器放在 data-drafts）
    var drafts = {};
    try { drafts = JSON.parse(dlg.getAttribute('data-drafts') || '{}') || {}; } catch (e) { drafts = {}; }
    function fillDraft(kind) {
        var d = drafts[kind], t = document.getElementById('w-title'), b = document.getElementById('w-body'), note = document.getElementById('w-draft-note');
        if (!d || !t || !b || t.value !== '' || b.value !== '') { return; }
        t.value = d.title || ''; b.value = d.body || '';
        if (b.luEditor) { b.luEditor.refresh(); } // 內文是表情編輯框（js/emoji-picker.js）：草稿存的是代碼，帶回時換成圖
        if (t.luEditor) { t.luEditor.refresh(); } // 標題也是（12/24 lutt5）
        var v = document.getElementById('w-visibility'); if (v && d.visibility) { v.value = d.visibility; }
        [t, b].forEach(count);
        if (note) { note.textContent = '已經帶入您今天 ' + d.time + ' 自動存的草稿（只有您自己看得到，今天半夜 12 點前沒發佈會自動清掉）。不要了就把標題和內文清空。'; }
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-write-dialog]'), function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            opener = a;
            document.getElementById('w-is_prayer').value = a.getAttribute('data-write-dialog');
            fillDraft(a.getAttribute('data-write-dialog') === '1' ? 'prayer' : 'diary');
            dlg.showModal();
            var wt = document.getElementById('w-title');
            (wt.luEditor ? wt.luEditor.ed : wt).focus(); // 標題換成表情編輯框時，原欄位藏起來了
        });
    });
    dlg.querySelector('[data-close]').addEventListener('click', function () { dlg.close(); });
    // 預覽（設計稿）：用 textContent 放字，不會把內容當 HTML；照片用本機網址，不上傳
    // 預覽內文：表情代碼換成選擇器裡同一張小圖（白名單＝面板上有的；其他照原字），全部用 DOM 節點、不用 innerHTML
    function previewBody(el, text) {
        el.textContent = '';
        var re = /\[lu:(?:char|obj)-[a-z_]+\]/g, last = 0, m;
        while ((m = re.exec(text)) !== null) {
            var src = dlg.querySelector('[data-emoji="' + m[0] + '"] img');
            if (!src) { continue; }
            el.appendChild(document.createTextNode(text.slice(last, m.index)));
            var img = document.createElement('img');
            img.className = 'lu-emoji'; img.src = src.getAttribute('src'); img.alt = src.alt; img.width = 28; img.height = 28;
            el.appendChild(img);
            last = m.index + m[0].length;
        }
        el.appendChild(document.createTextNode(text.slice(last)));
    }
    var pbtn = dlg.querySelector('.write-preview-btn'), pv = document.getElementById('write-preview');
    if (pbtn && pv) {
        pbtn.hidden = false;
        pbtn.addEventListener('click', function () {
            var open = pv.hidden;
            if (open) {
                var prayer = document.getElementById('w-is_prayer').value === '1', tag = pv.querySelector('.write-preview-tag');
                tag.textContent = prayer ? '代禱事項' : '心情日記';
                tag.className = 'write-preview-tag tag ' + (prayer ? 'tag-prayer' : 'tag-diary'); // 跟牆上的標籤同色
                previewBody(pv.querySelector('.write-preview-heading'), document.getElementById('w-title').value || '（還沒寫標題）'); // 標題也有表情
                previewBody(pv.querySelector('.write-preview-body'), document.getElementById('w-body').value || '（還沒寫內文）');
                var f = document.getElementById('w-image').files[0], img = pv.querySelector('.write-preview-img');
                if (f) { img.src = URL.createObjectURL(f); img.hidden = false; } else { img.hidden = true; }
            }
            pv.hidden = !open;
            pbtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            pbtn.textContent = open ? '收起預覽' : '預覽';
            if (open) { pv.scrollIntoView({ block: 'nearest' }); } // 預覽在對話框最下面，打開時捲到看得到
        });
    }
    dlg.addEventListener('close', function () { if (opener) { opener.focus(); } });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } }); // 點對話框外面的暗處
})();
