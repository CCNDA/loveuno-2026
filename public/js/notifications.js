// 通知鈴浮動框（<details>）：點外面、按 Esc 關；按 Esc 時焦點回到鈴
(function () {
    var box = document.querySelector('details.notif');
    if (!box) { return; }
    document.addEventListener('click', function (e) { if (box.open && !box.contains(e.target)) { box.open = false; } });
    // 浮動框右上角的 ×：有 JS 才露出來；按了關掉、焦點回到鈴
    var closeBtn = box.querySelector('[data-notif-close]');
    if (closeBtn) {
        closeBtn.hidden = false;
        closeBtn.addEventListener('click', function () { box.open = false; box.querySelector('summary').focus(); });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && box.open) { box.open = false; box.querySelector('summary').focus(); }
    });
})();
