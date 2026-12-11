// 少量動態效果（熊叔叔 12/1 改版會議：按鈕 hover 變色、內容淡入、傳紙條時小紙條飛出去；不要飛來飛去、不影響操作）。0.45.81
// 1. 內容淡入：卡片、日記牆項目「捲進畫面」時淡入＋往上 8px，只跑一次。
//    一開始就在畫面裡的不動（不會先空白再出現）；沒有 JS、沒有 IntersectionObserver 時什麼都不藏。
//    只用 opacity／transform，不改版面尺寸（不影響 CLS）。
// 2. 傳紙條送出：從送出鈕飛出一張小信封往右上淡出（約 600ms）。
//    不 preventDefault、不等動畫，表單照常馬上送出；頁面換走就算了。
// 系統設定「減少動態效果」時兩個都不做（CSS 也有一層保險）。
(function () {
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduce) { return; }

    // ---- 1. 內容淡入 ----
    var SELECTOR = 'main .wall-card, main .card, main .feature-card, main .member-card, main .story-card, main .diary-item';
    var io = null;
    if ('IntersectionObserver' in window) {
        io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) { return; }
                var el = en.target;
                io.unobserve(el);
                el.classList.add('motion-in');
                // 卡片裡的 .button 也有 transition，子元素的 transitionend 會冒泡上來；只認卡片自己的（小布 12/9）
                var onEnd = function (e) { if (e.target === el) { done(); } };
                var done = function () { el.removeEventListener('transitionend', onEnd); el.classList.remove('motion-pending', 'motion-in'); };
                el.addEventListener('transitionend', onEnd);
                setTimeout(done, 600); // 保險：transitionend 沒來也要收乾淨
            });
        }, { rootMargin: '0px 0px -24px 0px' });
    }

    function prepare(root) {
        if (!io) { return; }
        var vh = window.innerHeight || document.documentElement.clientHeight;
        // 先讀（全部位置）再寫（標記、加 class）：交替讀寫會每張卡片都強制重排一次（小雙 12/11）
        var fresh = Array.prototype.filter.call((root || document).querySelectorAll(SELECTOR), function (el) { return !el.dataset.motion; });
        var below = fresh.map(function (el) { return el.getBoundingClientRect().top >= vh; }); // 已經在畫面裡（或在上面）：照原樣顯示
        fresh.forEach(function (el, i) {
            el.dataset.motion = '1';
            if (!below[i]) { return; }
            el.classList.add('motion-pending');
            io.observe(el);
        });
    }

    prepare(document);
    document.addEventListener('wall:more', function () { prepare(document); }); // 日記牆往下拉接的下一批
    document.addEventListener('focusin', function (e) {
        var card = e.target && e.target.closest ? e.target.closest('.motion-pending') : null;
        if (!card || !io) { return; }
        io.unobserve(card);
        card.classList.remove('motion-pending', 'motion-in');
    });

    // ---- 2. 傳紙條：小信封飛出去 ----
    var SVG = '<svg viewBox="0 0 36 28" width="36" height="28" aria-hidden="true" focusable="false">' +
        '<rect x="1.5" y="1.5" width="33" height="25" rx="3" fill="#fff" stroke="currentColor" stroke-width="2.5"/>' +
        '<path d="M3 4l15 11L33 4" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/>' +
        '<path d="M18 21.5c-2.6-2-4.2-3.3-4.2-4.9 0-1.1.8-1.9 1.9-1.9.9 0 1.6.5 2.3 1.3.7-.8 1.4-1.3 2.3-1.3 1.1 0 1.9.8 1.9 1.9 0 1.6-1.6 2.9-4.2 4.9z" fill="currentColor"/>' +
        '</svg>';

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-note-fly') || e.defaultPrevented) { return; }
        var btn = e.submitter || form.querySelector('[type="submit"]');
        if (!btn) { return; }
        var r = btn.getBoundingClientRect();
        var fly = document.createElement('span');
        fly.className = 'note-fly';
        fly.setAttribute('aria-hidden', 'true');
        fly.innerHTML = SVG;
        fly.style.left = Math.round(r.left + r.width / 2 - 18) + 'px';
        fly.style.top = Math.round(r.top + r.height / 2 - 14) + 'px';
        // 對話框（showModal）在最上層，要放進對話框裡才看得到
        (form.closest('dialog[open]') || document.body).appendChild(fly);
        var gone = function () { if (fly.parentNode) { fly.parentNode.removeChild(fly); } };
        fly.addEventListener('animationend', gone, { once: true });
        setTimeout(gone, 900);
    });
})();
