// 愛諾園表情選擇器（partials/emoji-picker）：點表情 → 在 textarea 游標位置插入代碼、觸發 input（字數計數、草稿自動存都會跟著動）。
// 插入後面板不關，可以連點幾個；超過字數上限就不插入，用 status 說明。分頁照 tablist：點或左右鍵切換。
(function () {
    Array.prototype.forEach.call(document.querySelectorAll('.emoji-picker[data-emoji-for]'), function (box) {
        var ta = document.getElementById(box.getAttribute('data-emoji-for'));
        var panel = box.querySelector('.emoji-panel');
        var status = box.querySelector('.emoji-status');
        if (!ta || !panel) { return; }
        var start = ta.value.length, end = ta.value.length;
        // 打開面板時焦點會離開 textarea，先記住游標位置
        function remember() { start = ta.selectionStart; end = ta.selectionEnd; }
        ta.addEventListener('select', remember);
        ta.addEventListener('keyup', remember);
        ta.addEventListener('mouseup', remember);
        ta.addEventListener('input', remember);
        ta.addEventListener('blur', remember);

        panel.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-emoji]');
            if (!btn) { return; }
            var code = btn.getAttribute('data-emoji');
            var max = ta.maxLength > 0 ? ta.maxLength : Infinity;
            if (Array.from(ta.value).length - Array.from(ta.value.slice(start, end)).length + code.length > max) {
                status.textContent = '字數快滿了，放不下這個表情。';
                return;
            }
            ta.value = ta.value.slice(0, start) + code + ta.value.slice(end);
            start = end = start + code.length;
            ta.setSelectionRange(start, end);
            ta.dispatchEvent(new Event('input', { bubbles: true }));
            status.textContent = '已插入「' + btn.title + '」';
        });

        panel.addEventListener('toggle', function (e) {
            if (e.newState === 'closed') { ta.focus(); ta.setSelectionRange(start, end); }
        });

        // 不支援 popover 的瀏覽器（iOS Safari 16 以前）：面板會整片攤開、關閉鈕沒作用 → 改用 hidden 開關，排在輸入框下面（小布 12/19 審查）
        if (!('popover' in HTMLElement.prototype)) {
            panel.hidden = true;
            Array.prototype.forEach.call(box.querySelectorAll('[popovertarget]'), function (b) {
                b.addEventListener('click', function () {
                    panel.hidden = b.getAttribute('popovertargetaction') === 'hide' ? true : !panel.hidden;
                    if (panel.hidden) { ta.focus(); ta.setSelectionRange(start, end); }
                });
            });
        }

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
