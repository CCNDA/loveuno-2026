// 日記牆按「重新整理」回到頁首（公測回饋，熊叔叔 12/24 轉：iPhone Safari 往下滑再重新整理，不會跳回最上面）。
// 原因：瀏覽器預設 history.scrollRestoration = 'auto'，重新整理也會捲回原本的位置；日記牆是一批一批接上去的，
// 重新整理後只剩第一批、內容也換了，停在中間很怪。我們自己沒有記捲動位置的程式（wall-scroll.js 只接下一批）。
// 做法：只有「這次是重新整理」才改成 manual（不還原、停在頁首）；離開這頁時（pagehide）改回 auto，
// 所以從日記頁按「上一頁」回來，瀏覽器照常回到原本看到的位置。網址帶 #d123 這種錨點時不動（要跳到那張卡片）。
// 放在 <head> 同步執行（不加 defer）：要在瀏覽器還原捲動位置之前設好。
(function () {
    try {
        if (!('scrollRestoration' in history) || location.hash) { return; }
        var nav = performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
        var reload = nav ? nav.type === 'reload' : (performance.navigation && performance.navigation.type === 1);
        if (!reload) { return; }
        history.scrollRestoration = 'manual';
        window.scrollTo(0, 0);
        window.addEventListener('pagehide', function () { history.scrollRestoration = 'auto'; });
    } catch (e) { /* 舊瀏覽器：照瀏覽器原本的做法 */ }
})();
