// 約會表單：選「主日聚會」但日期不是週日時，即時提醒會員確認日期（不擋送出，保留週六晚崇拜等例外）
// 約會頁和個人首頁的「約會」對話框共用同一個表單（欄位 id 有前綴 d-），所以用 data-sunday-check 找表單、用 name 找欄位
// 原始做法：小雙 12/14 補丁 2a5d316；改成共用表單版本：小芯 12/16
(function () {
    if (window.__meetupSunday) {
        return;
    }
    window.__meetupSunday = true;

    var weekdays = ['日', '一', '二', '三', '四', '五', '六'];

    function parseLocalDate(val) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec((val || '').trim());
        if (!m) {
            return null;
        }
        var y = parseInt(m[1], 10);
        var mo = parseInt(m[2], 10);
        var d = parseInt(m[3], 10);
        var dt = new Date(y, mo - 1, d);   // 本地日期，避免 new Date('YYYY-MM-DD') 當成 UTC 差一天
        if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== d) {
            return null;
        }
        return dt;
    }

    function wire(form) {
        var dateEl = form.querySelector('input[name="meet_on"]');
        var actEl = form.querySelector('select[name="activity"]');
        var hintEl = form.querySelector('[data-sunday-hint]');
        if (!dateEl || !actEl || !hintEl) {
            return;
        }
        function update() {
            var dt = parseLocalDate(dateEl.value);
            if (actEl.value === 'sunday' && dt && dt.getDay() !== 0) {
                hintEl.textContent = '提醒：您選的 ' + dateEl.value.trim() + ' 是星期' + weekdays[dt.getDay()] + '，不是週日。如果教會主日聚會在週日，請確認日期有沒有選錯。';
                hintEl.hidden = false;
            } else {
                hintEl.textContent = '';
                hintEl.hidden = true;
            }
        }
        dateEl.addEventListener('change', update);
        dateEl.addEventListener('input', update);
        actEl.addEventListener('change', update);
        update();
    }

    function init() {
        var forms = document.querySelectorAll('form[data-sunday-check]');
        for (var i = 0; i < forms.length; i++) {
            wire(forms[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
