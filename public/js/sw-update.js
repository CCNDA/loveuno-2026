// 已經開過推播的裝置：每次開頁面檢查 sw.js 有沒有新版（只更新已經註冊的，不幫沒開推播的人註冊）。
// 12/21 熊叔叔的 iPhone 還在跑 10/29 版 sw.js，推播文字的修正一直沒到手機上；push.js 只在帳號設定頁才會註冊／更新。
(function () {
  if (!('serviceWorker' in navigator)) return;
  navigator.serviceWorker.getRegistration('/').then(function (r) { if (r) return r.update(); }).catch(function () {});

  // 登出時把這台裝置的推播 endpoint 一起送出，伺服器刪掉這台的訂閱（小雙 12/21 審查：登入過期後重登的 session
  // 不記得這台開過推播，登出後 /push/peek 還問得到前一個人的消息）。1.5 秒問不到就照常登出。
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || f.dataset.pushEp === '1' || !/\/logout$/.test(f.getAttribute('action') || '')) return;
    e.preventDefault();
    f.dataset.pushEp = '1';
    var done = false;
    var go = function (ep) {
      if (done) return;
      done = true;
      if (ep) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = 'push_endpoint'; i.value = ep;
        f.appendChild(i);
      }
      f.submit();
    };
    setTimeout(function () { go(null); }, 1500);
    navigator.serviceWorker.getRegistration('/')
      .then(function (r) { return r ? r.pushManager.getSubscription() : null; })
      .then(function (s) { go(s ? s.endpoint : null); }, function () { go(null); });
  }, true);
})();
