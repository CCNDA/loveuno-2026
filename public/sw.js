// 愛諾園的 service worker：只處理推播（不快取頁面）。
// 推播沒有內容（伺服器不做加密），收到後回網站抓「您有幾封新紙條」再顯示（app/Http/Controllers/PushController::summary）。
// 新版裝好就接手，不等舊的分頁都關掉（12/21 熊叔叔的 iPhone 還在跑 10/29 版，推播文字修正一直沒生效）
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

function readJson(r) { return r && r.ok ? r.json() : null; }

self.addEventListener('push', function (event) {
  event.waitUntil(
    // 先用這台裝置的推播 endpoint 問（不靠登入：主畫面 App 的登入會過期，12/21 實測 /push/summary 401）；問不到再用登入問
    self.registration.pushManager.getSubscription()
      .then(function (sub) {
        if (!sub) return null;
        return fetch('/push/peek', { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify({ endpoint: sub.endpoint }) }).then(readJson);
      })
      .catch(function () { return null; })
      .then(function (d) {
        if (d && d.title) return d;
        return fetch('/push/summary', { credentials: 'include', headers: { 'Accept': 'application/json' } }).then(readJson).catch(function () { return null; });
      })
      .then(function (d) {
        d = d && d.title ? d : { title: '您有新的消息', body: '', url: '/' }; // 抓不到內容時的備用文字；不寫「愛諾園」（iPhone 自己會顯示 from 愛諾園；小布 12/18）
        return self.registration.showNotification(d.title, {
          body: d.body,
          icon: '/images/app/icon-192.png',
          badge: '/images/app/icon-192.png',
          tag: 'loveuno',
          renotify: true,
          data: { url: d.url }
        });
      })
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '/';
  event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      if ('focus' in list[i]) { list[i].navigate(url); return list[i].focus(); }
    }
    return clients.openWindow(url);
  }));
});
