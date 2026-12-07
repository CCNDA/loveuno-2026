// Google Ad Manager 版位（熊叔叔 2026-12-01；Asana 1221042962143694）。
// 頁面上每個 [data-gpt-unit] 容器定義成一個 300x250 版位再顯示；容器由 partials/ad-slot、partials/wall-feed-ad 輸出。
// gpt.js 載不到（被擋廣告的外掛擋掉、離線）時什麼都不做，版位留白，不影響頁面其他功能。
// 2026-12-07 日記牆每 10 篇一格（熊叔叔 TG）：
//   ・看不到的格子（手機版藏起來的第二個）不要廣告，免得算曝光卻沒人看到
//   ・js/wall-scroll.js 接上新的一批後會發 wall:more 事件，這裡再把新的格子補上
(function () {
  'use strict';
  if (!document.querySelector('[data-gpt-unit]')) { return; }
  window.googletag = window.googletag || { cmd: [] };
  var started = false;

  function visible(el) {
    return el.getClientRects().length > 0;
  }

  function fill() {
    var gt = window.googletag;
    var ids = [];
    Array.prototype.forEach.call(document.querySelectorAll('[data-gpt-unit]:not([data-gpt-done])'), function (el) {
      if (!visible(el)) { return; }
      el.setAttribute('data-gpt-done', '1');
      var slot = gt.defineSlot(el.getAttribute('data-gpt-unit'), [300, 250], el.id);
      if (slot) { slot.addService(gt.pubads()); ids.push(el.id); }
    });
    if (!started) {
      gt.pubads().enableSingleRequest();
      gt.pubads().collapseEmptyDivs(false); // 沒有廣告時保留 300x250 的位置，版面不跳動
      gt.enableServices();
      started = true;
    }
    ids.forEach(function (id) { gt.display(id); });
  }

  window.googletag.cmd.push(fill);
  document.addEventListener('wall:more', function () { window.googletag.cmd.push(fill); });
})();
