{{-- 心情日記牆的卡片（一批 10 篇）。首頁和「往下拉接下一批」（HomeController，X-Wall-More）共用。$diaries、$scope、$kind --}}
        @php
            // 2026-12-07 每 10 篇插一格廣告：這一批前面已經有幾篇（第 2 批從 10 開始算）
            $wallOffset = method_exists($diaries, 'currentPage') ? ($diaries->currentPage() - 1) * $diaries->perPage() : 0;
        @endphp
        @foreach ($diaries as $d)
            <li>
                <article class="wall-card" id="d{{ $d->id }}" aria-labelledby="wall-d{{ $d->id }}">
                    <header class="wall-card-head">
                        @include('partials.avatar', ['user' => $d->user])
                        <div>
                            <p class="wall-author">@include('partials.member-name', ['u' => $d->user]) @include('partials.gender-icon', ['gender' => $d->user->profile?->gender, 'label' => true])@if ($d->user->approvedVerifications()->isNotEmpty()) <img src="{{ asset('images/brand/verified-badge.svg') }}" alt="已認證" width="15" height="15" class="verified-badge">@endif</p>
                            <p class="meta"><time datetime="{{ $d->published_on->toDateString() }}">{{ $d->published_on->format('Y-m-d') }}</time>・<span class="tag {{ $d->is_prayer ? 'tag-prayer' : 'tag-diary' }}">{{ $d->is_prayer ? '代禱事項' : '心情日記' }}</span> @if($d->visibility === 'private')・<span class="tag">只有自己看得到</span>@endif @if ($d->isHidden())・<span class="tag tag-hidden">管理員已隱藏，別人看不到</span>@endif</p>
                        </div>
                    </header>
                    <h3 id="wall-d{{ $d->id }}" class="wall-title"><a href="{{ route('diaries.show', $d) }}">{{ \App\Support\LuEmoji::title($d->title) }}</a></h3>
                    {{-- 2026-11-30 熊叔叔 TG：先「文字多一點、可以直接展開」，21:0x 再改「字太多了，應該只有三行就好，需要再展開」。
                         全文都在頁面上（讀屏軟體、搜尋都看得到），CSS 只露 3 行（.wall-body-clamp）；
                         「展開全文」先 hidden，js/wall-expand.js 量到真的超過 3 行才露出（短的不出現按鈕），按了就地展開／收起。換行照原文。 --}}
                    <p class="excerpt wall-body wall-body-clamp" id="wall-body-{{ $d->id }}">{!! \App\Support\LuEmoji::rich($d->body) !!}</p>
                    <p class="wall-expand" hidden><button type="button" class="wall-expand-btn read-more" data-wall-expand aria-controls="wall-body-{{ $d->id }}" aria-expanded="false">展開全文<span class="visually-hidden" data-no-ui-terms>：{{ \App\Support\LuEmoji::plain($d->title) }}</span></button></p>
                    @if ($d->imageVisibleTo(auth()->user()))
                        <img class="diary-image" src="{{ \App\Support\PhotoUrl::diary($d, auth()->user(), true) }}" alt="{{ $d->user->name }}〈{{ \App\Support\LuEmoji::plain($d->title) }}〉附的照片" loading="lazy">
                    @endif
                    @include('diaries.partials.interact', ['from' => 'wall', 'wallScope' => $scope, 'wallKind' => $kind])
                    @include('diaries.partials.wall-comments', ['wallScope' => $scope, 'wallKind' => $kind])
                </article>
            </li>
            @if (($wallOffset + $loop->iteration) % 10 === 0)
                @include('partials.wall-feed-ad', ['n' => intdiv($wallOffset + $loop->iteration, 10)])
            @endif
        @endforeach
