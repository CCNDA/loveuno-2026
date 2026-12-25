// 愛諾園表情（partials/emoji-picker、partials/emoji-panel-shared）：輸入框裡直接看到圖（熊叔叔 12/23 TG「乙 要直接在框裡看到圖」），
// 面板排在框下面不蓋住（「表情符號會直接蓋到輸入，看不到點了什麼」）。紙條、日記本文、日記留言、首頁牆的快速留言共用。
// 做法：在原本的 textarea／input 前面放一個可編輯框（role=textbox），原欄位藏起來但留在表單裡；框一有變動就把內容換回代碼 [lu:char-amen]
// 寫回原欄位並觸發 input，所以送出、字數計數、草稿自動存都照舊讀原欄位。沒 JS 時照舊用原欄位。
// 安全：使用者打的、貼上的都只當文字節點；只有白名單代碼（面板上有的）才變成 <img>；不用 innerHTML。
// 中文輸入法選字中（compositionstart～compositionend）不序列化、不觸發 input（草稿自動存不會存到選字中的半個字）。
// 字數：一個表情算 1 字（window.luLen；後端 App\Rules\LuMax／LuEmoji::length 同規則）。
(function () {
    var RE = /\[lu:(?:char|obj)-[a-z_]+\]/g;
    var KNOWN = {}; // 整頁的白名單（所有面板上的代碼）；luLen 只把這些算 1 字（小布 12/23 審查第 3 項：不認得的照字元數算，跟後端 LuEmoji::length 一致）
    Array.prototype.forEach.call(document.querySelectorAll('.emoji-panel [data-emoji]'), function (b) { KNOWN[b.getAttribute('data-emoji')] = true; });
    // 換行一律算 1 字（\r\n、\r 先換成 \n；後端 LuEmoji::normalize 同規則，小布第 2 項）
    window.luLen = function (s) {
        return Array.from(String(s).replace(/\r\n?/g, '\n').replace(RE, function (m) { return KNOWN[m] ? '★' : m; })).length;
    };
    if (!window.getSelection) { return; }
    document.documentElement.classList.add('lu-emoji-js'); // 首頁牆快速留言的表情鈕靠這個 class 才露出（沒 JS 不出現）

    function knownFrom(panel) {
        var known = {}; // 代碼 → 圖與中文名（面板上的就是白名單）
        Array.prototype.forEach.call(panel.querySelectorAll('[data-emoji]'), function (b) {
            known[b.getAttribute('data-emoji')] = { src: b.querySelector('img').getAttribute('src'), alt: b.title };
        });
        return known;
    }

    // 把一個 textarea／input 換成可以顯示表情圖的編輯框；回傳 { ed, insert(code), refresh() }，也掛在 field.luEditor
    function makeEditor(field, known, status) {
        if (field.luEditor) { return field.luEditor; }
        var single = field.tagName === 'INPUT';
        // 字數上限：data-lu-max（一個表情算 1 字，日記標題用；maxlength 是實際字元上限）優先，沒有就用 maxlength
        var max = field.hasAttribute('data-lu-max') ? parseInt(field.getAttribute('data-lu-max'), 10) : (field.maxLength > 0 ? field.maxLength : Infinity);
        var ed = document.createElement('div');
        ed.className = 'lu-editor' + (single ? ' lu-editor-single' : '');
        ed.id = field.id + '-editor';
        try { ed.contentEditable = 'plaintext-only'; } catch (e) { /* 不支援就用 true，下面自己擋格式與貼上 */ }
        if (ed.contentEditable !== 'plaintext-only') { ed.contentEditable = 'true'; }
        ed.setAttribute('role', 'textbox');
        if (!single) { ed.setAttribute('aria-multiline', 'true'); }
        ed.spellcheck = false;
        var label = document.querySelector('label[for="' + field.id + '"]');
        if (label) {
            if (!label.id) { label.id = field.id + '-label'; }
            ed.setAttribute('aria-labelledby', label.id);
            label.addEventListener('click', function (e) { e.preventDefault(); ed.focus(); });
        }
        // 原欄位的錯誤狀態跟著鏡到編輯框：一開始的 @error，以及之後自動存草稿 422、位元組上限提示（js/autosave.js、js/write-dialog.js 改的是原欄位）
        function mirror() {
            ['aria-describedby', 'aria-invalid'].forEach(function (a) { if (field.hasAttribute(a)) { ed.setAttribute(a, field.getAttribute(a)); } else { ed.removeAttribute(a); } });
        }
        mirror();
        if (window.MutationObserver) { new MutationObserver(mirror).observe(field, { attributes: true, attributeFilter: ['aria-describedby', 'aria-invalid'] }); }
        if (field.required) { ed.setAttribute('aria-required', 'true'); field.required = false; } // 藏起來的 required 欄位會讓瀏覽器擋送出又找不到焦點
        if (field.placeholder) { ed.setAttribute('data-placeholder', field.placeholder); }
        if (!single) { ed.style.minHeight = ((field.rows || 3) * 1.7) + 'em'; }
        field.parentNode.insertBefore(ed, field);
        field.hidden = true;
        // 錯誤摘要的連結（#body）改把焦點放到框上
        Array.prototype.forEach.call(document.querySelectorAll('a[href="#' + field.id + '"]'), function (a) {
            a.addEventListener('click', function (e) { e.preventDefault(); ed.focus(); });
        });

        function img(code) {
            var k = known[code], el = document.createElement('img');
            el.className = 'lu-emoji';
            el.src = k.src; el.alt = k.alt; el.title = k.alt; el.width = 28; el.height = 28;
            el.draggable = false;
            el.setAttribute('data-code', code);
            return el;
        }
        // 文字 → 節點：白名單代碼變圖，其他一律文字節點
        function nodes(text) {
            var f = document.createDocumentFragment(), last = 0, m;
            RE.lastIndex = 0;
            while ((m = RE.exec(text)) !== null) {
                if (!known[m[0]]) { continue; }
                if (m.index > last) { f.appendChild(document.createTextNode(text.slice(last, m.index))); }
                f.appendChild(img(m[0]));
                last = m.index + m[0].length;
            }
            if (last < text.length) { f.appendChild(document.createTextNode(text.slice(last))); }
            return f;
        }
        // 節點 → 文字：圖換回代碼；<br> 與區塊（<div>/<p>）換成換行；最後一個 <br> 是瀏覽器放的空行佔位，不算
        function ser(node) {
            var out = '';
            for (var c = node.firstChild; c; c = c.nextSibling) {
                if (c.nodeType === 3) {
                    out += c.data;
                } else if (c.nodeName === 'IMG') {
                    out += c.getAttribute('data-code') || '';
                } else if (c.nodeName === 'BR') {
                    if (c.nextSibling !== null) { out += '\n'; }
                } else if (c.nodeType === 1) {
                    var block = /^(DIV|P|LI)$/.test(c.nodeName);
                    if (block && out !== '' && out.slice(-1) !== '\n') { out += '\n'; }
                    var inner = ser(c);
                    // 空的區塊（<div><br></div>）是一個空行：contenteditable=true 或 Android 按 Enter 時會出現（小布第 6 項）
                    out += (block && inner === '') ? '\n' : inner;
                    if (block && c.nextSibling && out.slice(-1) !== '\n') { out += '\n'; }
                }
            }
            return out;
        }
        var composing = false;
        function sync() {
            if (composing) { return; }
            var v = ser(ed).replace(/\u00a0/g, ' '); // contenteditable 的連續空白會變成不斷行空白，換回一般空白
            if (single) { v = v.replace(/\n/g, ' '); }
            field.value = v;
            field.dispatchEvent(new Event('input', { bubbles: true })); // 字數計數、草稿自動存
        }
        function refresh() { // 別的程式改了原欄位的值（例如對話框帶回今天的草稿）→ 框照新值重畫
            ed.textContent = '';
            ed.appendChild(nodes(single ? field.value.replace(/\n/g, ' ') : field.value));
            saved = null;
        }

        // 記住游標（點面板時焦點離開框）；只在框有焦點時記：插入後瀏覽器會晚一步調整舊選取範圍，不能拿來蓋掉剛插好的位置
        var saved = null;
        document.addEventListener('selectionchange', function () {
            var s = window.getSelection();
            if (document.activeElement === ed && s.rangeCount && ed.contains(s.anchorNode)) { saved = s.getRangeAt(0).cloneRange(); }
        });
        function insertFrag(frag, addLen) {
            if (window.luLen(field.value) + addLen > max) {
                if (status) { status.textContent = '字數快滿了，放不下了。'; }
                return false;
            }
            // 框有焦點（貼上、打字中）用當下的游標；焦點在面板上時用記住的位置（selectionchange 是非同步的，記住的可能慢一步）
            var live = window.getSelection();
            var r = document.activeElement === ed && live.rangeCount && ed.contains(live.anchorNode) ? live.getRangeAt(0)
                : (saved && ed.contains(saved.startContainer) ? saved : null);
            if (!r) { r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); }
            var lastNode = frag.lastChild;
            r.deleteContents();
            r.insertNode(frag);
            if (lastNode) { r.setStartAfter(lastNode); r.collapse(true); }
            saved = r.cloneRange();
            if (document.activeElement === ed) {
                var s = window.getSelection();
                s.removeAllRanges();
                s.addRange(r);
            }
            sync();
            return true;
        }

        ed.addEventListener('compositionstart', function () { composing = true; });
        ed.addEventListener('compositionend', function () { composing = false; sync(); });
        // 框自己的 input 不往上傳（自動存只認原欄位送出的 input）；選字中不序列化
        ed.addEventListener('input', function (e) { e.stopPropagation(); if (!e.isComposing) { sync(); } });
        // 貼上只收純文字（白名單代碼變圖）；不收拖放進來的東西
        ed.addEventListener('paste', function (e) {
            e.preventDefault();
            var t = ((e.clipboardData || window.clipboardData).getData('text/plain') || '').replace(/\r\n?/g, '\n');
            if (single) { t = t.replace(/\n/g, ' '); }
            if (t !== '') { insertFrag(nodes(t), window.luLen(t)); }
        });
        ed.addEventListener('drop', function (e) { e.preventDefault(); });
        // 複製／剪下：text/plain 放代碼（框內貼回來還是表情；小布第 5 項）
        function copyOut(e, cut) {
            var s = window.getSelection();
            if (!s.rangeCount || s.isCollapsed || !ed.contains(s.anchorNode) || !ed.contains(s.focusNode) || !e.clipboardData) { return; } // 選取兩端都要在框裡（小布複審第 6 項）
            var holder = document.createElement('div');
            holder.appendChild(s.getRangeAt(0).cloneContents());
            e.clipboardData.setData('text/plain', ser(holder));
            e.preventDefault();
            if (cut) { s.getRangeAt(0).deleteContents(); sync(); }
        }
        ed.addEventListener('copy', function (e) { copyOut(e, false); });
        ed.addEventListener('cut', function (e) { copyOut(e, true); });
        ed.addEventListener('beforeinput', function (e) {
            if (/^format/.test(e.inputType)) { e.preventDefault(); return; } // 粗體、斜體等快捷鍵
            // Enter 沒被 keydown 接到的（Android 鍵盤 keydown 常是 keyCode 229 / key "Unidentified"，小布複審第 5 項）：
            // 換行的 beforeinput 一定會來，在這裡做一樣的事（單行送出、多行插 <br>）。keydown 接到的已經 preventDefault，不會再來這裡。
            // 選字中的換行（多行框）交給瀏覽器確認選字；單行框一律當送出
            if ((e.inputType === 'insertParagraph' || e.inputType === 'insertLineBreak') && (single || !e.isComposing)) {
                e.preventDefault();
                enter();
                return;
            }
            // 打字到上限就不再收（中文選字中的不能擋，送出時後端會再檢查）
            if (e.inputType === 'insertText'
                && !e.isComposing && window.luLen(field.value) >= max && window.getSelection().isCollapsed) {
                e.preventDefault();
            }
        });
        ed.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) { return; } // 選字中的 Enter 是確認選字；229 交給 beforeinput
            e.preventDefault();
            enter();
        });
        function enter() {
            if (single) { // 單行（首頁牆快速留言）：Enter 跟原本的 input 一樣送出
                composing = false;
                sync();
                if (field.form) { field.form.requestSubmit ? field.form.requestSubmit() : field.form.submit(); }
                return;
            }
            // 多行：各瀏覽器 Enter 塞的東西不同，統一插一個 <br>
            if (window.luLen(field.value) >= max) { return; }
            var s = window.getSelection();
            if (!s.rangeCount) { return; }
            var r = s.getRangeAt(0), br = document.createElement('br');
            r.deleteContents();
            r.insertNode(br);
            // 游標在最後面時要多一個 <br>，新的一行才看得到游標
            if (!br.nextSibling || (br.nextSibling.nodeType === 3 && br.nextSibling.data === '' && !br.nextSibling.nextSibling)) {
                br.parentNode.insertBefore(document.createElement('br'), br.nextSibling);
            }
            r.setStartAfter(br);
            r.collapse(true);
            s.removeAllRanges();
            s.addRange(r);
            sync();
        }
        if (field.form) { field.form.addEventListener('submit', function () { composing = false; sync(); }, true); }

        var api = {
            ed: ed,
            insert: function (code) {
                if (!known[code]) { return false; }
                var f = document.createDocumentFragment();
                f.appendChild(img(code));
                return insertFrag(f, 1);
            },
            refresh: refresh
        };
        field.luEditor = api;
        refresh();
        return api;
    }

    function wirePanel(panel, onPick, onClose) {
        panel.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); onClose(); }
        });
        panel.querySelector('.emoji-close').addEventListener('click', onClose);
        panel.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-emoji]');
            if (btn) { onPick(btn); }
        });
        var tabs = Array.prototype.slice.call(panel.querySelectorAll('[role=tab]'));
        function select(tab) {
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
            });
            tab.focus();
        }
        tabs.forEach(function (t, i) {
            t.addEventListener('click', function () { select(t); });
            t.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                    e.preventDefault();
                    select(tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length]);
                }
            });
        });
    }
    // 打開面板時，讓「欄位標題（或輸入框）＋面板」都在畫面裡
    function reveal(anchor, panel) {
        var top = anchor.getBoundingClientRect().top;
        if (top < 0 || panel.getBoundingClientRect().bottom > window.innerHeight) {
            window.scrollBy(0, Math.min(top - 16, panel.getBoundingClientRect().bottom - window.innerHeight + 16));
        }
    }

    // ── 一個框配一個面板（紙條、日記本文、日記內頁留言） ──
    Array.prototype.forEach.call(document.querySelectorAll('.emoji-picker[data-emoji-for]'), function (box) {
        var field = document.getElementById(box.getAttribute('data-emoji-for'));
        var panel = box.querySelector('.emoji-panel'), toggle = box.querySelector('.emoji-toggle');
        var status = box.querySelector('.emoji-status');
        if (!field || !panel || !toggle) { return; }
        var editor = makeEditor(field, knownFrom(panel), status);
        toggle.hidden = false;
        var label = document.querySelector('label[for="' + field.id + '"]');
        function open(on) {
            panel.hidden = !on;
            toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
            if (on) { reveal(label || editor.ed, panel); }
        }
        toggle.addEventListener('click', function () { open(panel.hidden); });
        wirePanel(panel, function (btn) {
            if (editor.insert(btn.getAttribute('data-emoji'))) { status.textContent = '已插入「' + btn.title + '」'; }
        }, function () { open(false); toggle.focus(); });
    });

    // ── 整頁共用一個面板（首頁牆、個人頁牆每篇日記下的單行快速留言） ──
    // 表情鈕 [data-emoji-target] 是伺服器畫的（無限捲動載入的也有）→ 用事件委派；按了才把那個留言框換成編輯框、把面板搬到那個留言表單下面
    var shared = document.querySelector('[data-emoji-shared]');
    if (shared) {
        var sPanel = shared.querySelector('.emoji-panel'), sStatus = shared.querySelector('.emoji-status');
        var known = knownFrom(sPanel), current = null, currentToggle = null;
        function close() {
            sPanel.hidden = true;
            if (currentToggle) { currentToggle.setAttribute('aria-expanded', 'false'); currentToggle.focus(); }
        }
        document.addEventListener('click', function (e) {
            var toggle = e.target.closest('[data-emoji-target]');
            if (!toggle) { return; }
            var field = document.getElementById(toggle.getAttribute('data-emoji-target'));
            if (!field) { return; }
            var same = current === field && !sPanel.hidden;
            if (currentToggle && currentToggle !== toggle) { currentToggle.setAttribute('aria-expanded', 'false'); }
            if (same) { close(); return; }
            current = field;
            currentToggle = toggle;
            makeEditor(field, known, sStatus);
            var form = field.form || field.parentNode;
            form.parentNode.insertBefore(shared, form.nextSibling); // 面板排在這個留言表單下面，不蓋住框
            sPanel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            reveal(field.luEditor.ed, sPanel);
        });
        wirePanel(sPanel, function (btn) {
            if (current && current.luEditor && current.luEditor.insert(btn.getAttribute('data-emoji'))) {
                sStatus.textContent = '已插入「' + btn.title + '」';
            }
        }, close);
    }
})();
