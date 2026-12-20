// 防重複送出（熊叔叔 12/11「傳紙條 連續按到兩次沒做防呆」）：
// POST 表單送出後，這張表單在 8 秒內再送都不理，送出鈕變灰、顯示「送出中…」。
// 伺服器端另有 OnceSubmit 中介層擋同內容重送；這裡是讓人一看就知道已經按到了。
// 不想要的表單加 data-allow-resubmit。按「上一頁」回來（bfcache）會解開。
// 🔴 用 fetch 送出的表單（preventDefault 後自己送，例如阿們 data-pray-inline）一律加 data-allow-resubmit，自己防連按：
//    這裡比那些程式先註冊 submit，輪到這裡時 defaultPrevented 還是 false，會照鎖、把按鈕內容換成「送出中…」
//    （12/15 阿們圖示和人數被蓋掉、8 秒按不了；小布 12/15 審查建議寫在這裡）。
(function () {
  var LOCK_MS = 8000;

  function unlock(form) {
    delete form.dataset.sending;
    form.removeAttribute('aria-busy');
    var buttons = form.querySelectorAll('[data-once-label]');
    for (var i = 0; i < buttons.length; i++) {
      var b = buttons[i];
      b.disabled = false;
      b.textContent = b.getAttribute('data-once-label');
      b.removeAttribute('data-once-label');
    }
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    if (form.hasAttribute('data-allow-resubmit')) return;
    if (e.defaultPrevented) return; // 別的程式（例如確認框按取消）已經擋下，不鎖

    if (form.dataset.sending) {
      e.preventDefault();
      return;
    }
    form.dataset.sending = '1';
    form.setAttribute('aria-busy', 'true');

    var submitter = e.submitter;
    // 等這次送出把按鈕的 name/value 帶走之後才鎖按鈕
    setTimeout(function () {
      if (!form.dataset.sending) return;
      var buttons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
      for (var i = 0; i < buttons.length; i++) {
        var b = buttons[i];
        b.disabled = true;
        if (b === submitter && b.tagName === 'BUTTON' && !b.hasAttribute('data-once-label')) {
          b.setAttribute('data-once-label', b.textContent);
          b.textContent = '送出中…';
        } else if (!b.hasAttribute('data-once-label')) {
          b.setAttribute('data-once-label', b.textContent);
        }
      }
    }, 0);
    setTimeout(function () { unlock(form); }, LOCK_MS);
  });

  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    var forms = document.querySelectorAll('form[data-sending]');
    for (var i = 0; i < forms.length; i++) unlock(forms[i]);
  });
})();
