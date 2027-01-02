{{-- Google Analytics 4：只在正式站、後台以外的頁載入；網址和標題先遮過（App\Support\Analytics） --}}
@php($ga = isset($exception) ? null : \App\Support\Analytics::config(request()))
@if ($ga)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $ga['id'] }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        (function (ga) {
            // 上一頁不管是站內還是外站，都只送網域（路徑可能有編號、名字）；看不懂的不送
            var ref = '';
            try {
                var from = new URL(document.referrer);
                if (from.protocol === 'https:' || from.protocol === 'http:') { ref = from.origin + '/'; }
            } catch (e) { ref = ''; }
            // 只准做流量統計：廣告、廣告用的個人資料一律拒絕（後台設定以後被改開也不會送）
            gtag('consent', 'default', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
            gtag('js', new Date());
            gtag('config', ga.id, {
                page_location: ga.page_location,
                page_title: ga.page_title || document.title,
                page_referrer: ref,
                allow_google_signals: false,
                allow_ad_personalization_signals: false
            });
        })(@json($ga));
    </script>
@endif
