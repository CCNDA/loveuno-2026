// 心情日記牆：內文只露 3 行，真的超過 3 行才出現「展開全文」，按了就地展開／收起（熊叔叔 2026-11-30 TG）
// 往下拉自動接上來的卡片（wall-scroll.js）也要量：用 MutationObserver 看 .wall-list 新增的卡片
(function () {
    function measure(root) {
        var bodies = (root || document).querySelectorAll('.wall-body-clamp');
        Array.prototype.forEach.call(bodies, function (b) {
            var box = document.querySelector('[data-wall-expand][aria-controls="' + b.id + '"]');
            if (!box) { return; }
            var holder = box.closest('.wall-expand');
            // 收合狀態下內容比框高＝超過 3 行
            if (holder && b.scrollHeight > b.clientHeight + 1) { holder.hidden = false; }
        });
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-wall-expand]') : null;
        if (!btn) { return; }
        var body = document.getElementById(btn.getAttribute('aria-controls'));
        if (!body) { return; }
        var open = btn.getAttribute('aria-expanded') !== 'true';
        body.classList.toggle('wall-body-clamp', !open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.firstChild.nodeValue = open ? '收起' : '展開全文';
    });
    // 「留言 N」那顆當開關：展開／收起這張卡片的留言（熊叔叔 2026-12-02）。空白鍵也要能按（它是連結扮成按鈕）
    function toggleComments(btn, e) {
        var box = document.getElementById(btn.getAttribute('aria-controls'));
        if (!box) { return; } // 找不到就照連結原本的行為去單篇頁
        e.preventDefault();
        var open = box.hidden;
        box.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.classList.toggle('is-on', open);
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-comments-toggle]') : null;
        if (btn) { toggleComments(btn, e); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== ' ' && e.key !== 'Spacebar') { return; }
        var btn = e.target.closest ? e.target.closest('[data-comments-toggle]') : null;
        if (btn) { toggleComments(btn, e); }
    });
    function start() {
        measure(document);
        var list = document.querySelector('.home-wall .wall-list');
        if (list && 'MutationObserver' in window) {
            new MutationObserver(function () { measure(list); }).observe(list, { childList: true });
        }
        window.addEventListener('resize', function () { measure(document); });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
