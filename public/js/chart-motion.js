// 現況統計圖表進場動畫（熊叔叔 12/20 TG 選「甲 CSS 進場動畫」；Asana 1221684498503589）。只在 /stats、/admin/stats 載入。
// 圖表捲進畫面才加 .chart-go（一開始就在畫面裡的馬上加），動畫由 CSS 做、只跑一次：
//   長條從基線長出來、圓餅轉一圈展開、折線從左畫到右、數值隨後淡入、大數字從 0 數上來。
// 沒加 .chart-go 之前就是完整的靜態圖：沒有 JS、沒有 IntersectionObserver、系統設定「減少動態效果」時都照原樣，不會有藏起來出不來的圖。
// 數字只動「看得出是數字」的（1,234／56.7／89%），「少於 10」「—」不動；數完一定寫回原字。
(function () {
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduce || !('IntersectionObserver' in window)) { return; }

    var NUM = /^(\D*?)(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?(\D*)$/;
    var COUNT_MS = 900;

    function countUp(el) {
        var orig = el.textContent;
        if (/^少於/.test(orig.trim())) { return; } // 「少於 10」不是確切數字，不數（小布 12/20）
        var m = orig.trim().match(NUM);
        if (!m) { return; }
        var dec = m[3] ? m[3].length - 1 : 0;
        var target = parseFloat(m[2].replace(/,/g, '') + (m[3] || ''));
        if (!isFinite(target) || target <= 0) { return; }
        var grouping = m[2].indexOf(',') >= 0;
        var fmt = function (v) {
            return m[1] + v.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec, useGrouping: grouping }) + m[4];
        };
        var start = null;
        var step = function (now) {
            if (start === null) { start = now; }
            var t = Math.min(1, (now - start) / COUNT_MS);
            if (t >= 1) { el.textContent = orig; return; }
            var e = 1 - Math.pow(1 - t, 3); // 先快後慢
            el.textContent = fmt(target * e);
            requestAnimationFrame(step);
        };
        el.textContent = fmt(0);
        requestAnimationFrame(step);
    }

    function prepare(chart) {
        // 同一張圖裡的條、圖例、大數字一個接一個出來（最多錯開 12 個）
        ['.hbar-bar', '.vbar-bar', '.pyr-l .pyr-bar', '.pyr-r .pyr-bar', '.meter-fill', '.pie-legend li', '.stat-tile'].forEach(function (sel) {
            Array.prototype.forEach.call(chart.querySelectorAll(sel), function (el, i) {
                el.style.setProperty('--i', Math.min(i, 12));
            });
        });
        // 折線的點：照橫軸位置，畫線畫到那裡才冒出來
        Array.prototype.forEach.call(chart.querySelectorAll('.lchart-dot'), function (el) {
            el.style.setProperty('--t', (parseFloat(el.style.left) || 0) / 100);
        });
    }

    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (!en.isIntersecting) { return; }
            var chart = en.target;
            io.unobserve(chart);
            chart.classList.add('chart-go');
            Array.prototype.forEach.call(chart.querySelectorAll('.stat-num'), countUp);
        });
    }, { threshold: 0.2 });

    // 圖表（role="img"）和大數字列（.stat-tiles 是真的文字，不是 role="img"）
    Array.prototype.forEach.call(document.querySelectorAll('main [role="img"], main .stat-tiles'), function (chart) {
        prepare(chart);
        io.observe(chart);
    });
})();
