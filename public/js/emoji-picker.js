// 愛諾園表情（partials/emoji-picker）：輸入框裡直接看到圖（熊叔叔 12/23 TG「乙 要直接在框裡看到圖」），面板排在框下面不蓋住（「看不到點了什麼」）。
// 做法：在原本 textarea 前面放一個可編輯框（role=textbox），textarea 藏起來但留在表單裡；框一有變動就把內容換回代碼 [lu:char-amen] 寫回 textarea，
// 送出、字數計數、草稿自動存都照舊讀 textarea。沒 JS 時照舊用 textarea。
// 安全：使用者打的、貼上的都只當文字節點；只有白名單代碼（面板上有的）才變成 <img>；不用 innerHTML。
// 字數：一個表情算 1 字（window.luLen；後端 App\Rules\LuMax／LuEmoji::length 同規則）。
(function () {
    var RE = /\[lu:(?:char|obj)-[a-z_]+\]/g;
    window.luLen = function (s) { return Array.from(String(s).replace(RE, '★')).length; };

    Array.prototype.forEach.call(document.querySelectorAll('.emoji-picker[data-emoji-for]'), function (box) {
        var ta = document.getElementById(box.getAttribute('data-emoji-for'));
        var panel = box.querySelector('.emoji-panel'), toggle = box.querySelector('.emoji-toggle');
        var status = box.querySelector('.emoji-status');
        if (!ta || !panel || !toggle || !window.getSelection) { return; }
        var max = ta.maxLength > 0 ? ta.maxLength : Infinity;

        var known = {}; // 代碼 → 圖與中文名（面板上的就是白名單）
        Array.prototype.forEach.call(panel.querySelectorAll('[data-emoji]'), function (b) {
            known[b.getAttribute('data-emoji')] = { src: b.querySelector('img').getAttribute('src'), alt: b.title };
        });

        // ── 可編輯框 ──
        var ed = document.createElement('div');
        ed.className = 'lu-editor';
        ed.id = ta.id + '-editor';
        try { ed.contentEditable = 'plaintext-only'; } catch (e) { /* 不支援就用 true，下面自己擋格式與貼上 */ }
        if (ed.contentEditable !== 'plaintext-only') { ed.contentEditable = 'true'; }
        ed.setAttribute('role', 'textbox');
        ed.setAttribute('aria-multiline', 'true');
        ed.spellcheck = false;
        var label = document.querySelector('label[for="' + ta.id + '"]');
        if (label) {
            if (!label.id) { label.id = ta.id + '-label'; }
            ed.setAttribute('aria-labelledby', label.id);
            label.addEventListener('click', function (e) { e.preventDefault(); ed.focus(); });
        }
        ['aria-describedby', 'aria-invalid'].forEach(function (a) { if (ta.hasAttribute(a)) { ed.setAttribute(a, ta.getAttribute(a)); } });
        if (ta.required) { ed.setAttribute('aria-required', 'true'); ta.required = false; } // 藏起來的 required 欄位會讓瀏覽器擋送出又找不到焦點
        if (ta.placeholder) { ed.setAttribute('data-placeholder', ta.placeholder); }
        ed.style.minHeight = ((ta.rows || 3) * 1.7) + 'em';
        ta.parentNode.insertBefore(ed, ta);
        ta.hidden = true;
        toggle.hidden = false;
        // 錯誤摘要的連結（#body）改把焦點放到框上
        Array.prototype.forEach.call(document.querySelectorAll('a[href="#' + ta.id + '"]'), function (a) {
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
        // 節點 → 文字：圖換回代碼；<br> 與區塊（<div>/<p>）換成換行；區塊最後一個 <br> 是瀏覽器放的空行佔位，不算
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
                    out += ser(c);
                    if (block && c.nextSibling && out.slice(-1) !== '\n') { out += '\n'; }
                }
            }
            return out;
        }
        function sync() {
            ta.value = ser(ed).replace(/\u00a0/g, ' '); // contenteditable 的連續空白會變成不斷行空白，換回一般空白
            ta.dispatchEvent(new Event('input', { bubbles: true })); // 字數計數、草稿自動存
        }
        ed.appendChild(nodes(ta.value));

        // 記住游標（點面板時焦點離開框）
        var saved = null;
        document.addEventListener('selectionchange', function () {
            var s = window.getSelection();
            // 只在框有焦點時記：點面板插入後，瀏覽器會晚一步調整舊選取範圍，不能拿來蓋掉剛插好的位置
            if (document.activeElement === ed && s.rangeCount && ed.contains(s.anchorNode)) { saved = s.getRangeAt(0).cloneRange(); }
        });
        function insert(frag, addLen) {
            if (window.luLen(ta.value) + addLen > max) {
                status.textContent = '字數快滿了，放不下了。';
                return false;
            }
            var r = saved && ed.contains(saved.startContainer) ? saved : null;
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

        ed.addEventListener('input', sync);
        // 貼上只收純文字（白名單代碼變圖）；不收拖放進來的東西
        ed.addEventListener('paste', function (e) {
            e.preventDefault();
            var t = ((e.clipboardData || window.clipboardData).getData('text/plain') || '').replace(/\r\n?/g, '\n');
            if (t !== '') { insert(nodes(t), window.luLen(t)); }
        });
        ed.addEventListener('drop', function (e) { e.preventDefault(); });
        ed.addEventListener('beforeinput', function (e) {
            if (/^format/.test(e.inputType)) { e.preventDefault(); return; } // 粗體、斜體等快捷鍵
            // 打字到上限就不再收（中文選字中的不能擋，送出時後端會再檢查）
            if ((e.inputType === 'insertText' || e.inputType === 'insertParagraph' || e.inputType === 'insertLineBreak')
                && !e.isComposing && window.luLen(ta.value) >= max && window.getSelection().isCollapsed) {
                e.preventDefault();
            }
        });
        // 只有一行的 contenteditable 在 Enter 時各瀏覽器塞的東西不同，統一插一個 <br>
        ed.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229) {
                e.preventDefault();
                if (window.luLen(ta.value) >= max) { return; }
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
        });
        var form = ta.form;
        if (form) { form.addEventListener('submit', sync, true); }

        // ── 面板：排在框下面（不蓋住），點一個插一個、不關 ──
        function open(on) {
            panel.hidden = !on;
            toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
            if (on) {
                // 手機上讓輸入框和面板都在畫面裡：從欄位標題開始捲到畫面上緣（標題、輸入框、面板一起看得到）
                var top = (label || ed).getBoundingClientRect().top;
                if (top < 0 || panel.getBoundingClientRect().bottom > window.innerHeight) {
                    window.scrollBy(0, top - 16);
                }
            }
        }
        toggle.addEventListener('click', function () { open(panel.hidden); });
        box.querySelector('.emoji-close').addEventListener('click', function () {
            open(false);
            toggle.focus();
        });
        panel.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); open(false); toggle.focus(); }
        });
        panel.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-emoji]');
            if (!btn || !known[btn.getAttribute('data-emoji')]) { return; }
            var f = document.createDocumentFragment();
            f.appendChild(img(btn.getAttribute('data-emoji')));
            if (insert(f, 1)) { status.textContent = '已插入「' + btn.title + '」'; }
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
    });
})();
