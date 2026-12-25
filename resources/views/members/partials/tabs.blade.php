{{-- 會員檔案的四個分頁（設計稿 PagePersonal PersonalTabNav：個人資料／自我介紹／心情日記／個人相簿）。$tab、$member、$p、$diaries
     2026-11-11 熊叔叔選「個人資料＋自我介紹合一頁，相簿日記仍分頁」：照設計稿 Profile 142:22363，「個人資料」頁上下兩張卡；
     「自我介紹」分頁鈕跳到同一頁的自我介紹卡，舊網址 ?tab=intro 也顯示同一頁
     2026-11-16 小鹿驗收第 10 題：點「自我介紹」後作用中仍標「個人資料」。改連 ?tab=intro#member-intro：
     內容照舊是合一頁、瀏覽器捲到自我介紹卡，作用中標示跟著點的那一顆（$current）——不用 JavaScript --}}
@php($current = $tab)
@php($tab = $tab === 'intro' ? 'info' : $tab)
{{-- 2026-12-15 會議：小螢幕點分頁後又從頁首開始，分頁列被擠到下面看不到（寒軒）→ 個人資料／相簿／日記加 #member-tabs，點了停在分頁列（熊叔叔「加錨點」） --}}
<nav class="center-subtabs member-tabs" id="member-tabs" aria-label="{{ $member->name }} 的檔案">
    <ul>
        @foreach (['info' => '個人資料', 'intro' => '自我介紹', 'album' => '個人相簿', 'diary' => '心情日記'] as $key => $label)
            @php($href = match ($key) { 'info' => route('members.show', $member) . '#member-tabs', 'intro' => route('members.show', ['user' => $member, 'tab' => 'intro']) . '#member-intro', default => route('members.show', ['user' => $member, 'tab' => $key]) . '#member-tabs' })
            <li><a href="{{ $href }}" @if($current === $key) aria-current="page" @endif>{{ $label }}</a></li>
        @endforeach
    </ul>
</nav>

@if ($tab === 'info')
{{-- 設計稿 Profile：「個人資料」「自我介紹」兩張白卡上下排 --}}
<div class="card profile-section">
    <div class="profile-section-head"><h2 class="profile-section-title">個人資料</h2>@if ($isMe ?? false)<a class="section-edit" href="{{ route('profile.edit') }}"><img src="{{ asset('images/brand/edit-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span class="visually-hidden">編輯個人資料</span></a>@endif</div>
    {{-- 熊叔叔 12/19 選「乙＋合一頁」（票 1221054502905594）：最上面一排速覽膠囊，下面分三小組、每組標題配一個圖示 --}}
    @php($groups = $p->detailGroups())
    @if (empty($groups))
        <p>這位會員還沒有填個人資料。</p>
    @else
        @php($facts = $p->quickFacts())
        @if (! empty($facts))
            <ul class="pf-quick" aria-label="重點速覽">
                @foreach ($facts as $label => $value)
                    <li class="pf-pill"><span class="visually-hidden">{{ $label }}：</span>{{ $value }}</li>
                @endforeach
            </ul>
        @endif
        <div class="pf-groups">
            @foreach ($groups as $group => $g)
                <section class="pf-group" aria-labelledby="pf-group-{{ $loop->index }}">
                    <h3 class="pf-group-title" id="pf-group-{{ $loop->index }}">@include('members.partials.profile-icon', ['name' => $g['icon']])<span>{{ $group }}</span></h3>
                    {{-- 12/23 熊叔叔「排版需要更舒適的呈現方式」：每組一張淡底小卡，卡內小灰標籤在上、值在下；長值（教會、職業等超過六個字）跨兩欄 --}}
                    <dl class="pf-grid">
                        @foreach ($g['rows'] as $dt => $dd)
                            <div @class(['pf-item', 'is-wide' => mb_strlen((string) $dd) > 6])><dt>{{ $dt }}</dt><dd>{{ $dd }}</dd></div>
                        @endforeach
                    </dl>
                </section>
            @endforeach
        </div>
    @endif
</div>

<div class="card profile-section" id="member-intro">
    <div class="profile-section-head"><h2 class="profile-section-title">自我介紹</h2>@if ($isMe ?? false)<a class="section-edit" href="{{ route('profile.intro') }}"><img src="{{ asset('images/brand/edit-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span class="visually-hidden">編輯自我介紹</span></a>@endif</div>
    {{-- 12/23 熊叔叔「排版需要更舒適的呈現方式」：經句框滿寬；簡介、期待認識的人各自一段（小標在上），語言／興趣／運動用小膠囊並排
         （11/10 他說過「膠囊＋小標題排版不舒服」改成「｜」分隔；這次改版是整張卡重排，膠囊改小、跟段落分開，給他看過圖才送審） --}}
    {{-- 舊站搬來的金句只有經文文字、沒有書卷（小布 11/22）：沒有書卷時直接用 verse_text --}}
    @php($vt = $p->verse_book !== '' ? ($p->verse_text !== '' ? $p->verse_text : (\App\Support\Bible::verse((string) $p->verse_book, (int) $p->verse_chapter, (int) $p->verse_verse) ?? '')) : (string) $p->verse_text)
    @if ($p->verse_book !== '' || $vt !== '')
        {{-- 經句框（熊叔叔 12/19 選「乙」）：最愛的經句放在自我介紹卡最上面，框起來；舊站搬來的只有書卷章節、沒有經文時當下從經文庫查（熊叔叔 11/6）
             書卷章節先組成一個字串：Blade 的 @endif@if 黏在一起時第二個 @if 不會被編譯（11/11 整頁 500）；沒有書卷時不組出處（11/30） --}}
        @php($verseRef = $p->verse_book !== '' ? trim($p->verse_book . ' ' . $p->verse_chapter . ($p->verse_verse ? ':' . $p->verse_verse : '')) : '')
        <figure class="verse-card" aria-labelledby="verse-card-title">
            <p class="verse-card-title" id="verse-card-title">@include('members.partials.profile-icon', ['name' => 'verse'])<span>最愛的經句</span></p>
            @if ($vt !== '')<blockquote class="prose">{!! nl2br(e($vt)) !!}</blockquote>@endif
            @if ($verseRef !== '')<figcaption>{{ $verseRef }}</figcaption>@endif
        </figure>
    @endif
    @if ($p->intro || $p->hope || ! empty($p->hobbies) || ! empty($p->sports) || ! empty($p->languages))
        <div class="intro-blocks">
            @if ($p->intro)
                <section class="intro-block" aria-labelledby="intro-about"><h3 class="intro-label" id="intro-about">簡介</h3><p class="prose">{!! nl2br(e($p->intro)) !!}</p></section>
            @endif
            @php($tagGroups = array_filter([['languages', '慣用語言'], ['hobbies', '興趣嗜好'], ['sports', '喜愛的運動']], fn ($x) => ! empty($p->{$x[0]})))
            @if (! empty($tagGroups))
                <div class="intro-tags">
                    @foreach ($tagGroups as [$key, $label])
                        <section class="intro-block" aria-labelledby="intro-{{ $key }}"><h3 class="intro-label" id="intro-{{ $key }}">{{ $label }}</h3>
                            <ul class="pf-tags">@foreach (array_values($p->{$key}) as $item)<li class="pf-tag">{{ $item }}</li>@endforeach</ul>
                        </section>
                    @endforeach
                </div>
            @endif
            @if ($p->hope)
                <section class="intro-block" aria-labelledby="intro-hope"><h3 class="intro-label" id="intro-hope">期待認識的人</h3><p class="prose">{!! nl2br(e($p->hope)) !!}</p></section>
            @endif
        </div>
    @endif
    @php($love = \App\Support\LoveHistory::displayRows($p->love_history))
    @if (! empty($love))
        <h3 class="profile-subtitle" id="love-title">戀愛履歷</h3>
        <dl class="profile-list profile-list-qa" aria-labelledby="love-title">
            @foreach ($love as [$q, $a])
                <div><dt>{{ $q }}</dt><dd>{!! nl2br(e($a)) !!}</dd></div>
            @endforeach
        </dl>
    @endif
    @if (! $p->hasIntroduction() && empty($love))
        <p>這位會員還沒有寫自我介紹。</p>
    @endif
</div>
@elseif ($tab === 'diary')
<div class="card profile-section">
    <h2 class="profile-section-title">心情日記</h2>
    @if ($diaries->isEmpty())
        <p>還沒有心情日記。</p>
    @else
        {{-- 跟首頁心情日記牆同一套卡片（熊叔叔 2026-12-01「跟生活日記牆一樣…留言和阿們都可以直接按鈕，沒必要多跑一頁」「點標題可以進入單頁」；
             12/2「沒有跟首頁的日記牆一致」）：內文露 3 行＋展開全文、附圖、阿們當場按（pray-inline.js）、「留言 N」開關、留言框。
             這一頁都是同一位會員寫的，卡片上不重複放頭像和暱稱。送出後回到這一分頁的這一張（from=member）。 --}}
        <ol class="wall-list member-diary-list">
            @foreach ($diaries as $d)
                <li>
                    <article class="wall-card" id="d{{ $d->id }}" aria-labelledby="mdiary-{{ $d->id }}">
                        <p class="meta"><time datetime="{{ $d->published_on->toDateString() }}">{{ $d->published_on->format('Y-m-d') }}</time>・<span class="tag {{ $d->is_prayer ? 'tag-prayer' : 'tag-diary' }}">{{ $d->is_prayer ? '代禱事項' : '心情日記' }}</span>@if ($d->visibility === 'private')・<span class="tag">只有自己看得到</span>@endif @if ($d->isHidden())・<span class="tag tag-hidden">管理員已隱藏，別人看不到</span>@endif</p>
                        <h3 id="mdiary-{{ $d->id }}" class="wall-title"><a href="{{ route('diaries.show', $d) }}">{{ \App\Support\LuEmoji::title($d->title) }}</a></h3>
                        <p class="excerpt wall-body wall-body-clamp" id="wall-body-{{ $d->id }}">{!! \App\Support\LuEmoji::rich($d->body) !!}</p>
                        <p class="wall-expand" hidden><button type="button" class="wall-expand-btn read-more" data-wall-expand aria-controls="wall-body-{{ $d->id }}" aria-expanded="false">展開全文<span class="visually-hidden" data-no-ui-terms>：{{ \App\Support\LuEmoji::plain($d->title) }}</span></button></p>
                        @if ($d->imageVisibleTo(auth()->user()))
                            <img class="diary-image" src="{{ \App\Support\PhotoUrl::diary($d, auth()->user(), true) }}" alt="{{ $member->name }}〈{{ \App\Support\LuEmoji::plain($d->title) }}〉附的照片" loading="lazy">
                        @endif
                        @include('diaries.partials.interact', ['from' => 'member', 'page' => $diaries->currentPage()])
                        @include('diaries.partials.wall-comments', ['from' => 'member', 'page' => $diaries->currentPage()])
                    </article>
                </li>
            @endforeach
        </ol>
        {{ $diaries->links('partials.pagination') }}
        <script src="{{ asset('js/wall-expand.js') }}?v={{ $appVersion }}" defer></script>
        @include('partials.emoji-panel-shared')
        <script src="{{ asset('js/emoji-picker.js') }}?v={{ $appVersion }}" defer></script>
    @endif
</div>
@else
<div class="card profile-section">
    <div class="profile-section-head"><h2 class="profile-section-title">個人相簿</h2>@if ($isMe ?? false)<a class="section-edit" href="{{ route('album.edit') }}"><img src="{{ asset('images/brand/edit-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span class="visually-hidden">編輯個人相簿</span></a>@endif</div>
    @include('members.partials.album')
</div>
@endif
