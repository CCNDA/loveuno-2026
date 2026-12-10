{{-- 個人首頁上面那張白卡（設計稿 Profile 142:22363）：
     上：封面——在「個人相簿」選的插圖 10 選 1（熊叔叔 2026-11-05「更正個人的封面是在這邊指定」「自己上傳拿掉」）
     下：大頭照疊在輪播下緣、暱稱、一句話、居住地／年齡、認證盾牌、最近登入／更新；右邊與您關係、解除、檢舉、傳紙條／送禮物／約會。
     $member、$isMe、$iBlocked --}}
@php
    $cp = $member->profile;
    $blocked = $iBlocked ?? false;
@endphp
<section class="card profile-card" aria-labelledby="member-name">
    @php($preset = $cp?->coverPreset() ?? 1)
    @php([$vSide, $vPos, $vBand] = \App\Models\Profile::COVER_LAYOUT[$preset ?? 1] ?? ['left', 8, '#f6f0e7'])
    <div class="profile-cover" style="--band: {{ $vBand }}; --vx: {{ $vPos }}%;">
        {{-- 手機用沒有經文字的版本，經文改在下面用網頁文字（熊叔叔 11/6「手機版封面圖字會太小」）；點圖放大的是有經文的原圖 --}}
        <picture>
            <source media="(max-width: 640px)" srcset="{{ asset('images/covers/cover-' . $preset . '-art.svg') }}">
            <img data-zoom src="{{ asset('images/covers/cover-' . $preset . '.svg') }}" alt="封面插圖（經文：{{ \App\Models\Profile::COVER_PRESETS[$preset] }}）" width="551" height="165">
        </picture>
        {{-- 手機版：經文用網頁文字疊在插圖空白處（熊叔叔 11/6 選 C），封面下面補同色的底給大頭照 --}}
        <p class="cover-verse v-{{ $vSide }}">{{ \App\Models\Profile::COVER_VERSES[$preset] }}<span class="cover-verse-ref">{{ \App\Models\Profile::COVER_PRESETS[$preset] }}</span></p>
    </div>

    <div class="profile-row">
        <div class="profile-avatar">@include('partials.avatar', ['user' => $member, 'size' => 'xl'])</div>
        <div class="profile-main">
            @php($approved = $blocked ? collect() : $member->approvedVerifications())
            <h1 id="member-name">{{ $member->name }}@if ($approved->isNotEmpty()) <img src="{{ asset('images/brand/verified-badge.svg') }}" alt="已認證" width="20" height="20" class="verified-badge">@endif @if($isMe) <span class="tag">我</span>@endif</h1>
            @if (! $blocked)
                @if (($cp?->headline ?? '') !== '')<p class="headline">{{ $cp->headline }}</p>@endif
                @php($where = collect([$cp?->live_place, $cp?->ageLabel()])->filter()->implode(' / '))
                @if ($where !== '')<p class="profile-where"><span aria-hidden="true">📍</span> {{ $where }}</p>@endif
                @php($badges = array_filter([
                    'phone' => $member->hasValidPhone() ? ['verify-phone', '手機已認證'] : null,
                    'job' => $approved->has('job') ? ['verify-email', '職業 Email 已認證'] : null,
                    'id' => $approved->has('id') ? ['verify-organization', '身分文件已認證'] : null,
                    'church' => $approved->has('church') ? ['verify-church', '教會週報已認證'] : null,
                ]))
                @if ($badges)
                    <ul class="profile-badges">
                        @foreach ($badges as [$icon, $label])<li><img src="{{ asset('images/brand/' . $icon . '.svg') }}" alt="{{ $label }}" width="28" height="28"></li>@endforeach
                    </ul>
                @endif
                <p class="meta">
                    最近登入：{{ $member->last_login_at ? \App\Support\Ago::days($member->last_login_at) : '—' }}
                    ・最近更新：{{ $cp?->content_updated_at ? \App\Support\Ago::days($cp->content_updated_at) : '—' }}
                </p>
            @endif
        </div>
        <div class="profile-side">
            @if (! $isMe && ! $blocked)
                @php($level = auth()->user()->friendLevelWith($member))
                {{-- 2026-11-30 熊叔叔 TG「協助設計按鈕，檢舉也是，要符合畫面一致性」：照 Figma Profile 關係列（216:5942）——「與您關係」後面接圖示＋文字的小按鈕（品牌棕、20px 圖示）。
                     解除關係、封鎖用 Figma 匯出的圖示（圓圈減號 216:5947、ban 216:5952）；Figma 的檢舉也用 ban，但封鎖更需要 ban，檢舉改用同大小的旗子，免得兩個長一樣。
                     封鎖從頁面底下搬上來，按了跳出對話框（data-dialog="block"，沒 JS 照舊到確認頁）。 --}}
                <div class="relationship rel-row">
                    <p class="rel-level">與您關係：<strong>{{ \App\Models\Friendship::LEVELS[$level] }}</strong></p>
                    <ul class="rel-actions">
                        @if ($level > 0)<li><a href="{{ route('friends.confirm', $member) }}"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M14 9H6V11H14V9Z" fill="currentColor"/><path d="M18 10C18 14.4183 14.4183 18 10 18C5.58172 18 2 14.4183 2 10C2 5.58172 5.58172 2 10 2C14.4183 2 18 5.58172 18 10ZM16.8 10C16.8 13.7555 13.7555 16.8 10 16.8C6.24446 16.8 3.2 13.7555 3.2 10C3.2 6.24446 6.24446 3.2 10 3.2C13.7555 3.2 16.8 6.24446 16.8 10Z" fill-rule="evenodd" clip-rule="evenodd" fill="currentColor"/></svg><span>解除關係</span></a></li>@endif
                        <li><a href="{{ route('reports.create', $member) }}"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M4.5 2.75a.75.75 0 0 1 .75.75v.6c1.7-.75 3.3-.6 4.9.15 1.5.7 2.9.8 4.6.05a.75.75 0 0 1 1.05.69v7.2a.75.75 0 0 1-.45.69c-2.1.92-3.9.8-5.75-.07-1.45-.68-2.75-.75-4.35.07v4.42a.75.75 0 0 1-1.5 0V3.5a.75.75 0 0 1 .75-.75Zm.75 3v6.4c1.75-.65 3.35-.5 4.95.25 1.4.66 2.65.8 4.05.33V5.4c-1.7.48-3.25.3-4.85-.45-1.4-.66-2.7-.73-4.15-.2Z" fill="currentColor"/></svg><span>檢舉</span></a></li>
                        <li><a href="{{ route('blocks.confirm', $member) }}" data-dialog="block"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M10 3C6.15 3 3 6.15 3 10C3 13.85 6.15 17 10 17C13.85 17 17 13.85 17 10C17 6.15 13.85 3 10 3ZM10 4.55556C11.2056 4.55556 12.3333 4.98333 13.2667 5.64444L5.64444 13.2667C4.98333 12.3333 4.55556 11.2056 4.55556 10C4.55556 7.00556 7.00556 4.55556 10 4.55556ZM10 15.4444C8.79444 15.4444 7.66667 15.0167 6.73333 14.3556L14.3556 6.73333C15.0167 7.66667 15.4444 8.79444 15.4444 10C15.4444 12.9944 12.9944 15.4444 10 15.4444Z" fill="currentColor"/></svg><span>封鎖</span></a></li>
                    </ul>
                </div>
            @endif
            @if (\App\Http\Controllers\NoteController::canNote(auth()->user(), $member))
                <p class="member-actions">
                    @if (\App\Http\Controllers\NoteController::canSendNote(auth()->user(), $member))
                        <a class="pill-action pill-note" href="{{ route('notes.show', $member) }}" data-dialog="note">傳紙條<span class="visually-hidden">給 {{ $member->name }}</span></a>
                    @endif
                    @if ($dialogs['sentToday'] ?? false) {{-- 熊叔叔 11/6 選甲：一直出現，今天送過就灰色「今天已送」 --}}
                        <span class="pill-action pill-gift is-done" aria-disabled="true"><img src="{{ asset('images/brand/gift.svg') }}" alt="" width="18" height="18"> 今天已送<span class="visually-hidden">禮物給 {{ $member->name }}，明天可以再送</span></span>
                    @else
                        <a class="pill-action pill-gift" href="{{ route('gifts.create', $member) }}" data-dialog="gift"><img src="{{ asset('images/brand/gift.svg') }}" alt="" width="18" height="18"> 送禮物</a>
                    @endif
                    @if (auth()->user()->friendLevelWith($member) >= 2) {{-- 約會：聊天好友以上才出現（熊叔叔 11/6「都要按照條件顯示」） --}}
                        <a class="pill-action pill-date" href="{{ route('meetups.create', $member) }}" data-dialog="date">約會<span class="visually-hidden">（邀請 {{ $member->name }}）</span></a>
                    @endif
                </p>
            @endif
        </div>
    </div>
</section>
