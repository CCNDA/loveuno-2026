// 傳紙條情書清單：按垃圾桶前先問一次（只刪自己這邊，刪了畫面上救不回來）。沒勾就交給伺服器回「請先勾選」
(function () {
    var form = document.getElementById('letters-form');
    if (!form) return;
    form.addEventListener('submit', function (e) {
        // form.elements 連「寫在表單外面、用 form="letters-form" 連回來」的勾選框也算得到（我的禮物的勾選在右邊禮物卡上，2026-12-05）
        var n = Array.prototype.filter.call(form.elements, function (el) { return el.type === 'checkbox' && el.checked; }).length;
        var msg = form.getAttribute('data-confirm') || '要刪除勾選的 {n} 張紙條嗎？只會從您這邊刪除，對方還看得到。';
        if (n > 0 && !window.confirm(msg.replace('{n}', n))) {
            e.preventDefault();
        }
    });
})();
