// 自己的東西右上角的齒輪選單（<details class="owner-menu">；熊叔叔 12/12）：點外面、按 Esc 關；按 Esc 時焦點回到齒輪
(function () {
    var menus = document.querySelectorAll('details.owner-menu');
    if (!menus.length) { return; }
    document.addEventListener('click', function (e) {
        Array.prototype.forEach.call(menus, function (m) { if (m.open && !m.contains(e.target)) { m.open = false; } });
    });
    // 用 Tab 離開選單（焦點移到 details 外面）就關（小布 12/12 審）
    Array.prototype.forEach.call(menus, function (m) {
        m.addEventListener('focusout', function (e) {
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
