// Google Ad Manager 版位（熊叔叔 2026-12-01；Asana 1221042962143694）。
// 頁面上每個 [data-gpt-unit] 容器定義成一個 300x250 版位再顯示；容器由 partials/ad-slot 輸出。
// gpt.js 載不到（被擋廣告的外掛擋掉、離線）時什麼都不做，版位留白，不影響頁面其他功能。
(function () {
  'use strict';
  var els = document.querySelectorAll('[data-gpt-unit]');
  if (!els.length) { return; }
  window.googletag = window.googletag || { cmd: [] };
  window.googletag.cmd.push(function () {
    var gt = window.googletag;
    var ids = [];
    Array.prototype.forEach.call(els, function (el) {
      var slot = gt.defineSlot(el.getAttribute('data-gpt-unit'), [300, 250], el.id);
      if (slot) { slot.addService(gt.pubads()); ids.push(el.id); }
    });
    gt.pubads().enableSingleRequest();
    gt.pubads().collapseEmptyDivs(false); // 沒有廣告時保留 300x250 的位置，版面不跳動
    gt.enableServices();
    ids.forEach(function (id) { gt.display(id); });
  });
})();
