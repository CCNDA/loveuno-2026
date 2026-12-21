// 已經開過推播的裝置：每次開頁面檢查 sw.js 有沒有新版（只更新已經註冊的，不幫沒開推播的人註冊）。
// 12/21 熊叔叔的 iPhone 還在跑 10/29 版 sw.js，推播文字的修正一直沒到手機上；push.js 只在帳號設定頁才會註冊／更新。
(function () {
  if (!('serviceWorker' in navigator)) return;
  navigator.serviceWorker.getRegistration('/').then(function (r) { if (r) return r.update(); }).catch(function () {});
})();
