{{-- Google Analytics 4：只在正式站、後台以外的頁載入；網址和標題先遮過（App\Support\Analytics） --}}
@php($ga = isset($exception) ? null : \App\Support\Analytics::config(request()))
@if ($ga)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $ga['id'] }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        (function (ga) {
            var ref = document.referrer;
            // 站內換頁時，上一頁的網址也有編號：只送首頁網址。外面來的才照送
            if (ref.indexOf(location.origin + '/') === 0) { ref = location.origin + '/'; }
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
