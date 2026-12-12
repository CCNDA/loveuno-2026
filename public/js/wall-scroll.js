// 心情日記牆瀑布流：「載入更多心情日記」捲進畫面就自動抓下一批接在後面（熊叔叔 11/5）
// 抓失敗就留著連結，使用者自己按也能到下一頁
// 「到頁尾」鈕（熊叔叔 12/12「動態牆按不到頁尾」選乙）：按了先停自動載入、捲到頁尾；
// 停下來以後「載入更多心情日記」要自己按，按一次就接上下一批、恢復自動載入
(function () {
    var list = document.querySelector('.home-wall .wall-list');
    var status = document.getElementById('wall-status');
    var jump = document.querySelector('[data-wall-jump]');
    var footer = document.querySelector('.site-footer');
    if (!list || !('IntersectionObserver' in window)) { return; }
    var busy = false;
    var paused = false;
    var io = null;
    function say(t) { if (status) { status.textContent = t; } }
    function toFooter() {
        if (!footer) { return; }
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        footer.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'end' });
        if (!footer.hasAttribute('tabindex')) { footer.setAttribute('tabindex', '-1'); }
        footer.focus({ preventScroll: true });
    }
    function load(more) {
        if (busy) { return; }
        busy = true;
        if (io) { io.disconnect(); }
        more.textContent = '載入中…';
        fetch(more.href, { headers: { 'X-Wall-More': '1' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var items = doc.querySelectorAll('.wall-list > li');
                Array.prototype.forEach.call(items, function (li) { list.appendChild(document.adoptNode(li)); });
                var oldP = more.closest('.wall-more'), newP = doc.querySelector('.wall-more');
                if (newP) { oldP.replaceWith(document.adoptNode(newP)); } else { oldP.remove(); }
                say('又載入了 ' + items.length + ' 篇日記');
                document.dispatchEvent(new CustomEvent('wall:more')); // js/ads.js 補上新一批裡的廣告格（2026-12-07）
                busy = false;
                if (paused) { toFooter(); return; } // 抓到一半按了「到頁尾」：這批接上後再捲回頁尾（小布 12/12）
                watch();
            })
            .catch(function () { more.textContent = '載入更多心情日記'; busy = false; });
    }
    function watch() {
        var more = document.querySelector('[data-wall-more]');
        if (!more || paused) { return; }
        io = new IntersectionObserver(function (entries) {
            if (entries[0].isIntersecting && !busy && !paused) { load(more); }
        }, { rootMargin: '400px 0px' });
        io.observe(more);
    }
    // 停下來以後自己按「載入更多」：接上下一批，恢復自動載入
    document.addEventListener('click', function (e) {
        var more = e.target.closest && e.target.closest('[data-wall-more]');
        if (!more || !paused) { return; }
        e.preventDefault();
        paused = false;
        load(more);
    });
    if (jump && footer) {
        // 捲過第一個畫面才出現；回到上面、或頁尾已經在畫面裡就收起來（不蓋住頁尾）
        var onScroll = function () {
            jump.hidden = window.scrollY < window.innerHeight || footer.getBoundingClientRect().top < window.innerHeight;
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
        jump.addEventListener('click', function () {
            paused = true;
            if (io) { io.disconnect(); }
            toFooter();
            say('已停止自動載入，要看更多日記請按「載入更多心情日記」');
        });
    }
    watch();
})();
