// 自己的東西右上角的齒輪選單（<details class="owner-menu">；熊叔叔 12/12）：點外面、按 Esc 關；按 Esc 時焦點回到齒輪
(function () {
    var menus = document.querySelectorAll('details.owner-menu');
    if (!menus.length) { return; }
    document.addEventListener('click', function (e) {
        Array.prototype.forEach.call(menus, function (m) { if (m.open && !m.contains(e.target)) { m.open = false; } });
    });
    // 手指／滑鼠最後按在哪裡。iPhone Safari 點選單裡的「修改」時，會先把焦點從齒輪移到 <main>（focusout 的 relatedTarget＝main），
    // 下面的 focusout 若照樣關掉選單，連結在 click 之前就消失、點了沒反應（熊叔叔 12/15 TG「日記齒輪的修改點選沒反應」）。
    // 所以按在選單裡面的那一次不算「離開」；按鍵盤（Tab）時清掉，鍵盤離開照樣關。
    var pressedIn = null;
    document.addEventListener('pointerdown', function (e) { pressedIn = e.target; }, true);
    document.addEventListener('keydown', function () { pressedIn = null; }, true);
    // 用 Tab 離開選單（焦點移到 details 外面）就關（小布 12/12 審）
    Array.prototype.forEach.call(menus, function (m) {
        m.addEventListener('focusout', function (e) {
            if (pressedIn && m.contains(pressedIn)) { return; }
            if (m.open && e.relatedTarget && !m.contains(e.relatedTarget)) { m.open = false; }
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }
        Array.prototype.forEach.call(menus, function (m) {
            if (m.open) { m.open = false; m.querySelector('summary').focus(); }
        });
    });
})();
