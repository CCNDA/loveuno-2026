<!DOCTYPE html>
<html lang="zh-Hant-TW" class="fs-{{ auth()->user()?->font_size ?? 'medium' }}@if (auth()->user()?->font_family === 'huninn') ff-huninn @endif">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@hasSection('title')@yield('title')｜@endif愛諾園</title>
    <meta name="description" content="@yield('description', '愛諾園：基督徒單身交友，用信仰認識彼此。')">
    @php($canonical = isset($exception) ? null : \App\Support\Seo::canonical(request()))
    @if ($canonical)<link rel="canonical" href="{{ $canonical }}">@endif
    @stack('head')
    @include('partials.analytics')
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ $appVersion }}">
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <link rel="manifest" href="{{ asset('manifest.json') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/app/icon-192.png') }}">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="愛諾園">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if (auth()->user()?->font_family === 'huninn')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Huninn&display=swap">
    <link rel="stylesheet" href="{{ asset('css/huninn.css') }}?v={{ $appVersion }}">
    @endif
    <script src="{{ asset('js/tz.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/sw-update.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/error-focus.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/motion.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/once.js') }}?v={{ $appVersion }}" defer></script>
    {{-- 圖片放大：沒登入的人也看得到見證照片，所以不放在 @auth 裡（見證列表／單篇頁） --}}
    <script src="{{ asset('js/zoom.js') }}?v={{ $appVersion }}" defer></script>
    @auth<script src="{{ asset('js/side-menu.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/notifications.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/autosave.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/pray-inline.js') }}?v={{ $appVersion }}" defer></script>
    <script src="{{ asset('js/photo-pick.js') }}?v={{ $appVersion }}" defer></script>
    {{-- 電腦版上次收起選單：畫面出來前就收好，不會先閃一下 --}}
    <script>try { if (localStorage.getItem('lu-menu') === 'collapsed') { document.documentElement.classList.add('side-menu-collapsed'); } } catch (e) {}</script>@endauth
    <meta name="theme-color" content="#E5BBA2">
</head>
<body @auth class="has-bottom-nav has-side-menu{{ auth()->user()->is_admin && request()->routeIs('admin.*') ? ' admin-area' : '' }}" @endauth>
    @auth @php($unreadNotes = \App\Models\Note::unreadCountFor(auth()->user())) @endauth
    <a class="skip-link" href="#main">跳到主要內容</a>

    {{-- 公測橫幅（熊叔叔 11/23 10:0x TG 選甲；全站匯入後資料是真的，不能再說示範資料）；只在公測站（SEO_NOINDEX=true）顯示，正式站 T-0-7 拿掉就自動不見（2026-12-31） --}}
    @if (config('loveuno.seo_noindex'))
    <p class="demo-banner" role="note">這是新版愛諾園的<strong>公測站</strong>，資料跟舊站同步。有問題請按『<a href="{{ route('feedback.create', ['from' => request()->routeIs('feedback.*') ? \App\Http\Controllers\FeedbackController::fromQuery(request()) : request()->getRequestUri()]) }}" target="_blank" rel="noopener">回報問題<span class="visually-hidden">（開新分頁）</span></a>』告訴我們。</p>
    @endif

    @sectionMissing('bare')
    <header class="site-header">
        <div class="wrap header-row">
            {{-- Logo 取自 loveuno-web 版型（public/images/brand/README.txt）；白色字的 Logo 屬於「標誌」，不受文字對比規定 --}}
            @auth
                {{-- 設計稿手機頁首（Header/Mobile）左邊的選單按鈕，打開側邊選單（Figma 1156:11227） --}}
                <button type="button" class="menu-toggle" aria-expanded="false" aria-controls="side-menu">
                    <svg width="40" height="40" viewBox="0 0 40 40" aria-hidden="true" focusable="false"><circle cx="20" cy="20" r="20" fill="#B0876F"/><rect x="18.12" y="13.71" width="11.76" height="1.96" rx=".98" fill="#fff"/><rect x="10.29" y="19.59" width="19.59" height="1.96" rx=".98" fill="#fff"/><rect x="10.29" y="25.47" width="11.76" height="1.96" rx=".98" fill="#fff"/></svg>
                    <span class="visually-hidden">選單</span>
                </button>
            @endauth
            <a class="brand" href="{{ route('home') }}"><img src="{{ asset('images/brand/logo.svg') }}" alt="愛諾園 首頁" width="115" height="40"></a>
            @auth
                {{-- 設計稿頁首右邊（Figma Profile 142:22363）：通知鈴（點開浮動框）、頭像＋暱稱（我的檔案） --}}
                <ul class="header-icons">
                    <li>@include('partials.notifications')</li>
                    <li><a href="{{ route('me') }}" class="header-me">@include('partials.avatar', ['user' => auth()->user(), 'size' => 'sm'])<span class="header-me-name">{{ auth()->user()->name }}<span class="visually-hidden">（我的檔案）</span></span></a></li>
                </ul>
            @endauth
            <nav data-ui-terms aria-label="主選單">
                <ul class="nav">
                    @guest
                        <li><a class="header-login" href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>登入@if (config('loveuno.registration_open'))<span aria-hidden="true">/</span><span class="visually-hidden">或</span>註冊@endif</a></li>
                    @endguest
                    <li>
                        @include('partials.script-toggle')
                    </li>
                </ul>
            </nav>
        </div>
    </header>
    @endif
    @auth @include('partials.side-menu') @endauth
    {{-- 即時存檔的跳出訊息（白底、蜜桃框，跟通知框同一套；熊叔叔 11/5「要跳出訊息讓使用者知道」） --}}
    @auth<div id="toast" class="toast" role="status" aria-live="polite" hidden></div>@endauth

    <main id="main" tabindex="-1" class="@yield('main_class', 'wrap')">
        @include('partials.profile-nudge')
        {{-- 登入／註冊頁的 main 是左右兩欄格子，提示放這裡會變成一格大綠塊、把插圖擠走（熊叔叔 12/21 TG「版面怎麼長這樣？」）；那兩頁改在登入框裡顯示（partials.auth-status） --}}
        @if (session('status') && ! session('diary_saved') && trim($__env->yieldContent('main_class')) !== 'auth-page')
            @if (session('sent_motion') === 'gift')
            <p class="notice notice-sent" role="status">@include('partials.sent-motion', ['kind' => 'gift'])<span>{{ session('status') }}</span></p>
            @else
            <p class="notice" role="status">{{ session('status') }}</p>
            @endif
        @endif
        @yield('content')
    </main>

    @auth
        {{-- 手機底部選單（照 loveuno-web 切版：心情日記牆／寫心情日記／認識朋友／傳紙條／我的檔案） --}}
        {{-- 底部選單的字是刻意用短的（日記牆、寫日記）：五格放不下長的名稱。12/2 用詞統一成「心情日記」時這裡不改（熊叔叔 12/2「手機底部選單不用改，當時刻意縮字」） --}}
    <nav data-ui-terms class="bottom-nav" aria-label="手機快速選單">
            <ul>
                <li><a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif><img class="bn-icon" src="{{ asset('images/brand/nav-wall.svg') }}" alt="" width="24" height="24">日記牆</a></li>
                <li><a href="{{ route('diaries.create') }}" @if(request()->routeIs('diaries.create')) aria-current="page" @endif><img class="bn-icon" src="{{ asset('images/brand/nav-write.svg') }}" alt="" width="24" height="24">寫日記</a></li>
                <li><a href="{{ route('members.index') }}" @if(request()->routeIs('members.index')) aria-current="page" @endif><img class="bn-icon" src="{{ asset('images/brand/nav-friends.svg') }}" alt="" width="24" height="24">認識朋友</a></li>
                <li><a href="{{ route('notes.index') }}" @if(request()->routeIs('notes.*')) aria-current="page" @endif><img class="bn-icon" src="{{ asset('images/brand/nav-notes.svg') }}" alt="" width="24" height="24">傳紙條@if($unreadNotes > 0)<span class="badge bn-badge" aria-hidden="true">{{ $unreadNotes }}</span><span class="visually-hidden">，有 {{ $unreadNotes }} 則未讀</span>@endif</a></li>
                {{-- route('user') 在找不到會員（404）時還是字串，不是 User：先確認型別再比，不然 404 頁畫到這裡會丟例外、變成英文白頁（2026-12-03） --}}
                <li><a href="{{ route('me') }}" @if(request()->routeIs('members.show', 'profile.edit', 'photo.edit') && (! request()->route('user') || (request()->route('user') instanceof \App\Models\User && request()->route('user')->is(auth()->user())))) aria-current="page" @endif><img class="bn-icon" src="{{ asset('images/brand/nav-me.svg') }}" alt="" width="24" height="24">我的檔案</a></li>
            </ul>
        </nav>
    @endauth

    @sectionMissing('bare')
    <footer class="site-footer">
        <div class="wrap wrap-wide footer-row">
        <div class="footer-brand">
            <img src="{{ asset('images/brand/footer-logo.svg') }}" alt="愛諾園 LoveUNO" width="207" height="72" loading="lazy">
            @include('partials.social-links', ['class' => 'footer-social'])
        </div>
        <nav aria-label="網站資訊" class="footer-links">
            <ul>
                {{-- 設計稿 MainFooter；下載 APP 四項不做（新版是網頁，見 #42；熊叔叔 11/5「下載APP現在不用」） --}}
                <li><a href="{{ route('about') }}">關於愛諾園</a></li>
                <li><a href="{{ route('news.index') }}">站務公告</a></li>
                <li><a href="{{ route('love-stories.index') }}">愛的見證</a></li>
                <li><a href="{{ route('stats') }}">愛諾園現況</a></li>
                <li><a href="{{ route('faq') }}">常見問題</a></li>
                <li><a href="{{ route('contact') }}">聯絡我們</a></li>
                {{-- 回報問題／建議（熊叔叔 11/2 fb-A）：每一頁都有（沒登入也有），帶著現在這一頁；開新分頁，原頁寫到一半的不會不見；回報頁本身不放 --}}
                @unless (request()->routeIs('feedback.*'))<li><a href="{{ route('feedback.create', ['from' => request()->getRequestUri()]) }}" target="_blank" rel="noopener">回報問題／建議<span class="visually-hidden">（開新分頁）</span></a></li>@endunless
                <li><a href="{{ route('terms') }}">網站服務條款</a></li>
                <li><a href="{{ route('privacy') }}">隱私權政策</a></li>
                {{-- 會員規範（小霏 11/15 檢測：公開頁只有 /terms 連得到；Asana 1220543215782181） --}}
                <li><a href="{{ route('rules') }}">會員規範</a></li>
                <li><a href="{{ config('loveuno.links.devote') }}" rel="noopener">奉獻支持</a></li>
            </ul>
            <ul>
                <li><a href="{{ config('loveuno.links.ccnda') }}" rel="noopener">網路發展協會</a></li>
                <li><a href="{{ config('loveuno.links.church') }}" rel="noopener">教會名錄</a></li>
                <li><a href="{{ config('loveuno.links.books') }}" rel="noopener">屬靈共同書目</a></li>
                <li><a href="{{ config('loveuno.links.taiwanbible') }}" rel="noopener">台灣聖經網</a></li>
            </ul>
        </nav>
        </div>
        <div class="wrap wrap-wide footer-bottom">
            <p>網站服務由 中華基督教網路發展協會 提供　<span lang="en">Serve by Chinese Christian Network Development Association</span></p>
            <p class="version">版本 {{ $appVersion }}</p>
        </div>
    </footer>
    @endif
</body>
</html>
