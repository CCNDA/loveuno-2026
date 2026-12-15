// 圖片點了放大看（熊叔叔 11/5「這個需要點選他可以放大觀看，不然字都好小」）
// <img data-zoom>：點圖放大；<button data-zoom-src="…">：點按鈕放大那張；<a data-zoom-href href="大圖">：點連結在同頁放大（不換頁、不開新視窗）。
// 用 <dialog>，Esc 或點外面關，關掉焦點回原處（瀏覽器處理）
// 照片（data-zoom-href）：整張縮進螢幕、不出捲軸；同一個 data-zoom-group 的可以上一張／下一張、鍵盤左右、手機左右滑
// （熊叔叔 12/13「按螢幕大小呈現最大高度或最大寬度，不應該超過螢幕…上一張下一張，手機可以直接左右滑動」）
(function () {
    var SVG = 'http://www.w3.org/2000/svg';
    function chevron(d) {
        var s = document.createElementNS(SVG, 'svg');
        s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', '24'); s.setAttribute('height', '24'); s.setAttribute('aria-hidden', 'true');
        var p = document.createElementNS(SVG, 'path');
        p.setAttribute('d', d); p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor');
        p.setAttribute('stroke-width', '2.4'); p.setAttribute('stroke-linecap', 'round'); p.setAttribute('stroke-linejoin', 'round');
        s.appendChild(p);
        return s;
    }
    function navButton(cls, label, d) {
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'zoom-nav ' + cls; b.setAttribute('aria-label', label);
        b.appendChild(chevron(d));
        return b;
    }

    var dlg = document.createElement('dialog');
    dlg.className = 'zoom-dialog';
    dlg.setAttribute('aria-label', '放大的圖片');
    var close = document.createElement('button');
    close.type = 'button'; close.className = 'dialog-close'; close.setAttribute('aria-label', '關閉'); close.textContent = '×';
    var img = document.createElement('img');
    img.draggable = false; // 滑鼠拖照片時瀏覽器會開始「拖圖片」、把 pointer 事件取消，滑動就換不了張
    img.addEventListener('dragstart', function (e) { e.preventDefault(); });
    var prev = navButton('zoom-prev', '上一張', 'M15 5l-7 7 7 7');
    var next = navButton('zoom-next', '下一張', 'M9 5l7 7-7 7');
    var count = document.createElement('p');
    count.className = 'zoom-count'; count.setAttribute('aria-live', 'polite');
    dlg.appendChild(close); dlg.appendChild(img); dlg.appendChild(prev); dlg.appendChild(next); dlg.appendChild(count);
    document.body.appendChild(dlg);

    var group = [];   // 目前這組照片的 <a>
    var at = -1;      // 目前是第幾張（-1＝不是一組）

    // 很寬的圖（例如封面 551×165）：手機直拿時改成可以左右滑著看（小布 11/6「放大後跟原本一樣寬，經文還是看不清」）；照片模式不用，照片一律整張縮進螢幕
    img.addEventListener('load', function () {
        dlg.classList.toggle('zoom-wide', !dlg.classList.contains('zoom-photo') && img.naturalWidth > img.naturalHeight * 2);
    });
    function show(src, alt) { img.src = src; img.alt = alt || ''; }
    function open(src, alt, photo) {
        dlg.classList.toggle('zoom-photo', !!photo);
        if (!photo) { group = []; at = -1; }
        dlg.classList.toggle('zoom-gallery', group.length > 1);
        show(src, alt);
        if (dlg.showModal) { dlg.showModal(); } else { window.open(src); }
    }
    function altOf(a) { var im = a.querySelector('img'); return im ? im.alt : ''; }
    function preload(i) { if (i >= 0 && i < group.length) { (new Image()).src = group[i].href; } }
    function go(i) {
        if (i < 0 || i >= group.length) { return; }
        at = i;
        show(group[i].href, altOf(group[i]));
        prev.hidden = i === 0; next.hidden = i === group.length - 1;
        count.textContent = (i + 1) + ' / ' + group.length;
        preload(i - 1); preload(i + 1);
    }
    close.addEventListener('click', function () { dlg.close(); });
    prev.addEventListener('click', function () { go(at - 1); });
    next.addEventListener('click', function () { go(at + 1); });

    // 點背景關：照片模式的圖撐滿整個框（object-fit: contain），點在圖旁邊的空白也算背景
    var swiped = false;
    function onPicture(e) {
        if (!img.naturalWidth) { return true; }
        var r = img.getBoundingClientRect();
        var s = Math.min(r.width / img.naturalWidth, r.height / img.naturalHeight);
        var w = img.naturalWidth * s, h = img.naturalHeight * s;
        var x = r.left + (r.width - w) / 2, y = r.top + (r.height - h) / 2;
        return e.clientX >= x && e.clientX <= x + w && e.clientY >= y && e.clientY <= y + h;
    }
    function isBackground(e) {
        return e.target === dlg || (e.target === img && dlg.classList.contains('zoom-photo') && !onPicture(e));
    }
    dlg.addEventListener('click', function (e) {
        if (swiped) { swiped = false; return; }
        if (isBackground(e)) { dlg.close(); }
    });
    dlg.addEventListener('keydown', function (e) {
        if (at < 0 || e.altKey || e.ctrlKey || e.metaKey) { return; }
        if (e.key === 'ArrowLeft') { e.preventDefault(); go(at - 1); }
        else if (e.key === 'ArrowRight') { e.preventDefault(); go(at + 1); }
    });
    // 手機左右滑：橫向移動超過 50px、而且比直向多，就換張（往左滑＝下一張）；滑過之後那一下不算點背景
    // 手指輕點背景直接在 pointerup 關：Chrome 手機版左右滑過之後，之後的輕點常常不再送 click（12/15 實測）
    var sx = null, sy = 0;
    var eatClickUntil = 0;
    document.addEventListener('click', function (e) {
        if (eatClickUntil && Date.now() < eatClickUntil) { e.preventDefault(); e.stopPropagation(); }
        eatClickUntil = 0;
    }, true);
    dlg.addEventListener('pointerdown', function (e) {
        swiped = false; // 新的一下：上一次滑動留下的「不算點」作廢
        if (!e.isPrimary) { sx = null; return; }
        sx = e.clientX; sy = e.clientY;
    });
    dlg.addEventListener('pointerup', function (e) {
        if (sx === null) { return; }
        var dx = e.clientX - sx, dy = e.clientY - sy;
        sx = null;
        if (at >= 0 && Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
            swiped = true;
            setTimeout(function () { swiped = false; }, 400);
            go(dx < 0 ? at + 1 : at - 1);
        } else if (e.pointerType === 'touch' && Math.abs(dx) < 10 && Math.abs(dy) < 10 && isBackground(e)) {
            eatClickUntil = Date.now() + 600; // 框關了，瀏覽器接著送的 click 會落到底下的縮圖、又把照片打開：吃掉這一下
            dlg.close();
        }
    });
    dlg.addEventListener('pointercancel', function () { sx = null; });
    dlg.addEventListener('close', function () { img.removeAttribute('src'); group = []; at = -1; dlg.classList.remove('zoom-gallery', 'zoom-photo', 'zoom-wide'); });

    Array.prototype.forEach.call(document.querySelectorAll('img[data-zoom]'), function (el) {
        el.style.cursor = 'zoom-in'; el.tabIndex = 0; el.setAttribute('role', 'button');
        el.addEventListener('click', function () { open(el.src, el.alt); });
        el.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(el.src, el.alt); } });
    });
    // 連結：瀏覽器沒有 <dialog> 就不攔，照連結同頁開圖；按著 Ctrl／Shift／⌘ 或中鍵想另開分頁的也不攔
    Array.prototype.forEach.call(document.querySelectorAll('a[data-zoom-href]'), function (a) {
        if (!dlg.showModal) { return; }
        a.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
            e.preventDefault();
            var name = a.getAttribute('data-zoom-group');
            group = name ? Array.prototype.filter.call(document.querySelectorAll('a[data-zoom-href]'), function (x) { return x.getAttribute('data-zoom-group') === name; }) : [];
            at = -1;
            open(a.href, altOf(a), true);
            if (group.length > 1) { go(group.indexOf(a)); } else { group = []; }
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-zoom-src]'), function (b) {
        b.addEventListener('click', function () { open(b.getAttribute('data-zoom-src'), b.getAttribute('aria-label')); });
    });
})();
