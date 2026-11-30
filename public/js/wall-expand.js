// 生活日記牆：「展開全文／收起」就地展開（熊叔叔 2026-11-30 TG）
// 用事件委派，往下拉自動接上來的卡片（wall-scroll.js）也能用
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-wall-expand]') : null;
        if (!btn) { return; }
        var body = document.getElementById(btn.getAttribute('aria-controls'));
        if (!body) { return; }
        var rest = body.querySelector('.wall-more-text');
        var dots = body.querySelector('.wall-ellipsis');
        var open = btn.getAttribute('aria-expanded') !== 'true';
        if (rest) { rest.hidden = !open; }
        if (dots) { dots.hidden = open; }
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.firstChild.nodeValue = open ? '收起' : '展開全文';
    });
})();
