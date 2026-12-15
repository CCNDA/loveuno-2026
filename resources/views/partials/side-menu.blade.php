{{-- 側邊選單：照設計稿 Figma 1156:11227 的項目和順序（熊叔叔 2026-11-05「figma 應該有規劃選單的結構」）。
     設計稿下面的 App Store／Google Play 不放（新版是網頁，design-deviations #42）；會員中心設計稿沒有獨立一項，原本只能點頭像／暱稱進去；熊叔叔 2026-12-05 要選單也有一項，加在「我的禮物」下面。
     管理員的項目設計稿沒有，放在最後「管理」一段。
     寬螢幕（≥1200px，設計稿 Index 電腦版）固定在左邊開著（CSS 蓋過 hidden，沒有 JS 也看得到），☰／✕ 可以收起來；窄螢幕是 ☰ 打開的抽屜，role=dialog 由 side-menu.js 打開時才加。 --}}
@php($me = auth()->user())
<div class="side-menu" id="side-menu" hidden>
    <div class="side-menu-panel">
        <button type="button" class="side-menu-close"><span aria-hidden="true">×</span><span class="visually-hidden">關閉選單</span></button>
        {{-- 2026-12-15 會議（寒軒實測、熊叔叔 TG 選甲）：頭像、暱稱都到「個人檔案」（最常用；帳號管理是設定，不常用）；
             換大頭照是頭像右下的相機小圖示，自己一個連結 --}}
        <div class="side-menu-me">
            <span class="avatar-change">
                <a class="avatar-change-main" href="{{ route('profile.edit') }}">@include('partials.avatar', ['user' => $me])<span class="visually-hidden">我的個人檔案</span></a>
                <a class="avatar-change-badge-link" href="{{ route('photo.edit') }}"><img class="avatar-change-badge" src="{{ asset('images/brand/camera-badge.svg') }}?v={{ $appVersion }}" alt="" width="28" height="28"><span class="visually-hidden">換大頭照</span></a>
            </span>
            <a href="{{ route('profile.edit') }}" id="side-menu-title" class="side-menu-name">{{ $me->name }}<span class="visually-hidden">（個人檔案）</span></a>
        </div>
        <a class="side-menu-points" href="{{ route('center.points') }}"><span aria-hidden="true">♥</span> {{ number_format((int) $me->points) }} 點<span class="visually-hidden">（愛積點）</span></a>
        {{-- 在管理後台（admin.* 路由）時，整個選單換成管理選單；其他時候是會員站選單（熊叔叔 2026-12-02 選甲） --}}
        @if ($me->is_admin && request()->routeIs('admin.*'))
        <nav data-ui-terms aria-label="管理後台選單">
            <p class="side-menu-area">管理後台</p>
            <ul class="side-menu-list side-menu-admin">
                <li><a href="{{ route('admin.home') }}" @if(request()->routeIs('admin.home')) aria-current="page" @endif>總覽</a></li>
                @foreach (\App\Support\AdminMenu::items() as $it)
                    <li><a href="{{ route($it['route']) }}" @if(request()->routeIs($it['route'], $it['route'] . '.*')) aria-current="page" @endif>{{ $it['label'] }}@if($it['todo'] > 0)（{{ $it['todo'] }}<span class="visually-hidden"> {{ $it['unit'] }}</span>）@endif</a></li>
                @endforeach
            </ul>
            <ul class="side-menu-list side-menu-back">
                <li><a href="{{ route('home') }}"><span aria-hidden="true">←</span>&nbsp;回會員站</a></li>
                <li>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="side-menu-logout">登出</button>
                    </form>
                </li>
            </ul>
        </nav>
        @else
        <nav data-ui-terms aria-label="選單">
            <ul class="side-menu-list">
                <li><a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif>心情日記牆</a></li>
                <li><a href="{{ route('diaries.index', ['mine' => 1]) }}" @if(request()->routeIs('diaries.index') && request()->boolean('mine')) aria-current="page" @endif>我的心情日記</a></li>
                <li><a href="{{ route('members.index') }}" @if(request()->routeIs('members.index')) aria-current="page" @endif>認識朋友</a></li>
                <li><a href="{{ route('notes.index') }}" @if(request()->routeIs('notes.*')) aria-current="page" @endif>傳紙條@if(($unreadNotes ?? 0) > 0) <span class="badge" aria-hidden="true">{{ $unreadNotes }}</span><span class="visually-hidden">，有 {{ $unreadNotes }} 則未讀</span>@endif</a></li>
                <li><a href="{{ route('meetups.index') }}" @if(request()->routeIs('meetups.*')) aria-current="page" @endif>約會</a></li>
                {{-- 11/11 熊叔叔：會員頁是給別人看的，自己的入口放左邊選單（原本只有會員頁上方小膠囊連得到「我的朋友」） --}}
                <li><a href="{{ route('friends.index') }}" @if(request()->routeIs('friends.*')) aria-current="page" @endif>我的朋友</a></li>
                <li><a href="{{ route('gifts.index') }}" @if(request()->routeIs('gifts.index')) aria-current="page" @endif>我的禮物</a></li>
                {{-- 2026-12-05 熊叔叔 TG「選單要加一個會員中心」：帳號管理（通知方式、密碼…）、愛積點、交友條件原本只能點頭像進去，選單上看不到 --}}
                <li><a href="{{ route('profile.edit') }}" @if(request()->routeIs('center.*', 'settings.*')) aria-current="page" @endif>會員中心</a></li>
                <li><a href="{{ route('love-stories.index') }}" @if(request()->routeIs('love-stories.*')) aria-current="page" @endif>愛的見證</a></li>
                <li><a href="{{ route('about') }}" @if(request()->routeIs('about')) aria-current="page" @endif>關於愛諾園</a></li>
                <li><a href="{{ config('loveuno.links.devote') }}" rel="noopener">支持奉獻</a></li>
                <li><a href="{{ route('contact') }}" @if(request()->routeIs('contact')) aria-current="page" @endif>聯絡我們</a></li>
                <li><a href="{{ route('faq') }}" @if(request()->routeIs('faq')) aria-current="page" @endif>常見問題</a></li>
                <li>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="side-menu-logout">登出</button>
                    </form>
                </li>
            </ul>
            {{-- 管理員：會員站選單只留一個入口，管理功能在管理後台自己的選單（熊叔叔 2026-12-02） --}}
            @if ($me->is_admin)
                @php($adminTodo = \App\Support\AdminMenu::todoTotal())
                <ul class="side-menu-list side-menu-admin-entry">
                    <li><a href="{{ route('admin.home') }}">管理後台@if($adminTodo > 0) <span class="badge" aria-hidden="true">{{ $adminTodo }}</span><span class="visually-hidden">（{{ $adminTodo }} 件還沒處理）</span>@endif</a></li>
                </ul>
            @endif
        </nav>
        @endif
        {{-- 設計稿選單最下面：社群圖示、服務條款｜隱私權政策（Serve by 熊叔叔 11/5：選單不用寫） --}}
        @include('partials.social-links', ['class' => 'side-menu-social', 'light' => true])
        {{-- 手機頁首放不下繁简切換，放這裡（Salt Chang 在 Figma 留言：登入後也要能切換語言） --}}
        <p class="side-menu-script">@include('partials.script-toggle')</p>
        <p class="side-menu-legal"><a href="{{ route('terms') }}">服務條款</a><span aria-hidden="true">｜</span><a href="{{ route('privacy') }}">隱私權政策</a><span aria-hidden="true">｜</span><a href="{{ route('rules') }}">會員規範</a></p>
    </div>
</div>
