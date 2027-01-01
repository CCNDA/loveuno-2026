@extends('layouts.app')

@section('title', '會員管理：' . $member->name)
@section('main_class', 'wrap wrap-wide')

@section('content')
<h1>{{ $member->name }}（#{{ $member->id }}）</h1>
<ul class="rel-actions admin-member-links">
    <li><a href="{{ route('admin.members') }}">@include('partials.icon', ['name' => 'back'])<span>回會員管理</span></a></li>
    @unless ($member->deleted_at)<li><a href="{{ route('members.show', $member) }}">@include('partials.icon', ['name' => 'person'])<span>看他的會員檔案</span></a></li>@endunless
</ul>

{{-- 順序照手機：帳號 → 備註、管理 → 個人資料；寬螢幕時備註和管理在右欄 --}}
<div class="member-cols">
<div>
<section aria-labelledby="basic-title">
    <h2 id="basic-title">帳號</h2>
    <div class="member-id">
    @include('partials.avatar', ['user' => $member, 'size' => 'lg'])
    <dl class="report-meta">
        <dt>狀態</dt><dd>@include('admin.members.status', ['m' => $member])</dd>
        @if ($member->suspended_at)<dt>停權時間</dt><dd>{{ $member->suspended_at->shown()->format('Y/n/j H:i') }}</dd>@endif
        @if ($member->deleted_at)<dt>註銷時間</dt><dd>{{ $member->deleted_at->shown()->format('Y/n/j H:i') }}@if ($deletion)（@if ((int) $deletion->deleted_by === $member->id)本人註銷@elseif ($deletion->deleted_by)管理員 {{ $deletion->by_name }}（#{{ $deletion->deleted_by }}）代為註銷@endif）@endif</dd>@endif
        <dt>Email</dt><dd>{{ $member->email }}@if ($member->email_verified_at)（{{ $member->email_verified_at->shown()->format('Y/n/j') }} 驗證）@endif
            @if ($member->email_bounced_at)<br><strong>信箱無效</strong>（{{ $member->email_bounced_at->shown()->format('Y/n/j H:i') }} 退信：{{ $member->email_bounce_reason }}；停寄通知，等他重新驗證或改信箱）@endif</dd>
        <dt>手機</dt><dd>{{ $member->phone ?: '—' }}@if ($member->phone_verified_at)（{{ $member->phone_verified_at->shown()->format('Y/n/j') }} 驗證）@endif</dd>
        @if ($member->legacy_id)<dt>舊站會員編號</dt><dd>{{ $member->legacy_id }}</dd>@endif
        <dt>註冊</dt><dd>{{ $member->created_at?->shown()->format('Y/n/j H:i') }}</dd>
        <dt>最後登入</dt><dd>{{ $member->last_login_at?->shown()->format('Y/n/j H:i') ?? '—' }}</dd>
        <dt>愛諾積點</dt><dd>{{ $member->points }} 點</dd>
    </dl>
    </div>
    @if ($member->legacy_dormant_hidden)
        {{-- 舊站兩年沒登入關閉、還沒回新版登入（熊叔叔 2026-12-07 TG 甲） --}}
        <p class="hint">久未登入（舊站兩年沒登入，帳號被關閉），暫時對其他會員隱藏：不出現在列表、推薦，個人頁別人打不開。他本人登入後就會重新出現。</p>
    @endif
    @if ($member->legacy_profile_hidden)
        {{-- 舊站交友檔案沒完成或本人關閉（熊叔叔 2026-12-12 TG 甲） --}}
        <p class="hint">舊站交友檔案沒完成或本人關閉了，跟舊站一樣對其他會員隱藏：不出現在列表、推薦、好友，個人頁別人打不開。舊站「沒填完」的，他把基本資料填完就會出現；本人關閉的不會自動出現。</p>
    @endif
</section>
</div>

<div class="member-side">
<section aria-labelledby="notes-title">
    <h2 id="notes-title">內部備註</h2>
    <p class="hint">只有管理員看得到，會員看不到。一則一則累加，寫了就不能改；要更正請再加一則。</p>
    @if ($notes->isEmpty())
        <p>還沒有備註。</p>
    @else
        <ol class="plain-list admin-notes" reversed>
            @foreach ($notes as $n)
                <li id="admin-note-{{ $n->id }}"><p class="admin-note-meta">{{ $n->created_at->shown()->format('Y/n/j H:i') }}　{{ $n->admin?->name ?? '（帳號已不存在）' }}</p>
                    <p class="admin-note-body">{!! nl2br(e($n->body)) !!}</p></li>
            @endforeach
        </ol>
    @endif
    @php($bag = $errors->getBag('note'))
    <details class="admin-fold"@if ($bag->any()) open @endif>
    <summary><span class="admin-fold-title">加一則備註</span></summary>
    <div class="admin-fold-body">
    <form method="POST" action="{{ route('admin.members.notes', $member) }}" class="form" novalidate>
        @csrf
        <div class="field">
            <label for="note-body">加一則備註</label>
            <textarea id="note-body" name="body" rows="3" maxlength="{{ \App\Models\AdminMemberNote::MAX }}" required data-count
                      aria-describedby="note-body-count{{ $bag->has('body') ? ' note-body-error' : '' }}" @if ($bag->has('body')) aria-invalid="true" @endif>{{ $bag->any() ? old('body') : '' }}</textarea>
            <p id="note-body-count" class="char-count" aria-live="off"><span>{{ $bag->any() ? mb_strlen(old('body', '')) : 0 }}</span>/{{ \App\Models\AdminMemberNote::MAX }}</p>
            @if ($bag->has('body'))<p id="note-body-error" class="field-error" role="alert">{{ $bag->first('body') }}</p>@endif
        </div>
        <button type="submit" class="button">加上備註</button>
    </form>
    </div>
    </details>
</section>

{{-- 一件事一行，旁邊寫現在的狀態，點開才有表單（熊叔叔 2027-01-01：「一直往下拉有點過長了」）。送出被擋下來的、正在等處理的會自己打開。
     標題不放 <h3>：summary 在報讀軟體裡是按鈕，裡面的標題會不見 --}}
<section class="admin-folds" aria-labelledby="manage-title">
<h2 id="manage-title">管理</h2>
@unless ($member->deleted_at)
@php($phoneOk = $member->phone_verified_at !== null && $member->phone_verified_at->gte(\App\Support\Phone::cutoff()))
<details class="admin-fold" id="phone-title" @if (! $phoneOk && ($errors->getBag('phone')->any() || $member->phone_pending)) open @endif>
    <summary><span class="admin-fold-title">手機認證</span><span class="admin-fold-state">{{ $phoneOk ? '已認證' : ($member->wechatPhone() ? '申請微信認證，等您核對' : ($member->phone_verified_at ? '已經過期' : '還沒認證')) }}</span></summary>
    <div class="admin-fold-body">
    @if ($phoneOk)
        <p>已認證（{{ $member->phone_verified_at->shown()->format('Y/n/j') }}@if ($member->phone_manual_at)，管理員手動通過@endif）。</p>
    @else
        @php($pbag = $errors->getBag('phone'))
        <p>{{ $member->phone_verified_at ? '認證已經過期。' : '還沒認證。' }}@if ($member->phone_pending)會員在認證頁填的號碼：{{ $member->phone_pending }}。@endif @if ($member->wechatPhone())他申請用<strong>微信認證</strong>。@endif</p>
        @if ($phoneOwner ?? null)
            <p class="notice" role="note">注意：這個號碼已經是別的帳號認證過的（<a href="{{ route('admin.members.show', $phoneOwner) }}">#{{ $phoneOwner->id }} {{ $phoneOwner->name }}</a>）。號碼不能重複，手動通過的話只會通過認證，不會把這個號碼記成他的。請先確認是不是同一個人開了兩個帳號。</p>
        @endif
        <p class="hint">收不到簡訊的會員才用手動通過：請先確認是本人——會員要用「要認證的那支手機」傳簡訊來，來訊號碼跟他在認證頁填的號碼一樣才通過；中國大陸手機用微信的，要確認那個微信綁定的就是這支號碼；對不上、或他還沒填過號碼，請他先到認證頁填。</p>
        <form method="POST" action="{{ route('admin.members.phone-verify', $member) }}" class="form" novalidate onsubmit="return confirm('確定要手動通過這位會員的手機認證嗎？')">
            @csrf
            <div class="field">
                <label for="phone-note">怎麼核對的（必填，只有後台看得到）</label>
                <input id="phone-note" name="note" type="text" maxlength="200" required value="{{ old('note') }}" placeholder="例：12/2 來訊號碼與認證頁填的相同"
                       @if ($pbag->has('note')) aria-invalid="true" aria-describedby="phone-note-error" @endif>
                @if ($pbag->has('note'))<p id="phone-note-error" class="field-error">{{ $pbag->first('note') }}</p>@endif
            </div>
            <button type="submit" class="button">手動通過手機認證</button>
        </form>
    @endif
    </div>
</details>
@endunless

@unless ($member->deleted_at || $member->is_admin)
<details class="admin-fold" id="suspend-title" @if ($member->suspended_at || $errors->getBag('suspend')->any()) open @endif>
    <summary><span class="admin-fold-title">停用／停權</span><span class="admin-fold-state">{{ $member->suspended_at ? ($member->isOnHold() ? '停用中' : '停權中') : '沒有停用' }}</span></summary>
    <div class="admin-fold-body">
    @if ($member->suspended_at)
        @php($kindLabel = $member->isOnHold() ? '停用' : '停權')
        <p>{{ $kindLabel }}中{{ $member->isOnHold() ? '（帳號有問題）' : '' }}，原因：{{ $member->suspended_reason !== '' ? $member->suspended_reason : '（沒有記錄）' }}。解除後就可以登入，別人也看得到他（如果{{ $kindLabel }}前他自己沒有暫停帳號）。</p>
        @if ($member->legacyBlocked())
            <p class="hint">這是開站時從舊站帶過來的狀態。解除前請先看原因和舊站的紀錄。</p>
        @endif
            <form method="POST" action="{{ route('admin.members.unsuspend', $member) }}" onsubmit="return confirm('確定要解除這位會員的{{ $kindLabel }}嗎？')">
                @csrf
                <button type="submit" class="button">解除{{ $kindLabel }}</button>
            </form>
    @else
        @php($bag = $errors->getBag('suspend'))
        <p>兩種都是：不能登入（已經登入的會被登出）、別人看不到他的檔案和日記、不能傳紙條或送禮物給他。資料都留著，之後可以解除。差別在顯示的文字。</p>
        <form method="POST" action="{{ route('admin.members.suspend', $member) }}" class="form" novalidate
              onsubmit="var k = this.querySelector('input[name=kind]:checked'); if (!k) { alert('請先選「停用」或「停權」'); return false; } return confirm('確定要' + (k.value === 'hold' ? '停用' : '停權') + '這位會員嗎？')">
            @csrf
            <fieldset class="field">
                <legend>種類</legend>
                <label><input type="radio" name="kind" value="hold" @checked(old('kind') === 'hold')> 停用（帳號有問題）：他登入時看到「您的帳號有問題，請與我們聯繫」，別人看到「此會員帳號有問題，已停用」</label><br>
                <label><input type="radio" name="kind" value="ban" @checked(old('kind') === 'ban')> 停權（違規）：他登入時看到「這個帳號已經被停權了」，別人看不到他（當作不存在）</label>
                @if ($bag->has('kind'))<p class="field-error" role="alert">{{ $bag->first('kind') }}</p>@endif
            </fieldset>
            <div class="field">
                <label for="suspend-reason">原因</label>
                <p id="suspend-reason-hint" class="hint">會留在紀錄裡（會員看不到）。垃圾帳號請寫「垃圾帳號」。</p>
                <input id="suspend-reason" name="reason" type="text" maxlength="200" list="suspend-reasons" value="{{ old('reason') }}" required
                       aria-describedby="suspend-reason-hint{{ $bag->has('reason') ? ' suspend-reason-error' : '' }}" @if ($bag->has('reason')) aria-invalid="true" @endif>
                <datalist id="suspend-reasons">
                    @foreach ($suspendReasons as $r)<option value="{{ $r }}">@endforeach
                </datalist>
                @if ($bag->has('reason'))<p id="suspend-reason-error" class="field-error" role="alert">{{ $bag->first('reason') }}</p>@endif
            </div>
            <button type="submit" class="button button-secondary">送出</button>
        </form>
    @endif
    </div>
</details>
@endunless

@php($locked = $member->is_super_admin && ! auth()->user()->is_super_admin) {{-- 熊叔叔 11/2：最高管理員的資料只有最高管理員能改 --}}
@if ($locked)
<p class="meta">這位是最高管理員，婚姻狀況、積點、暱稱只有最高管理員能改。</p>
@endif
@if ($member->profile && ! $member->deleted_at && ! $locked)
<details class="admin-fold" id="marital-title" @if ($errors->getBag('marital')->any()) open @endif>
    <summary><span class="admin-fold-title">婚姻狀況</span><span class="admin-fold-state">{{ $member->profile->marital ?: '沒填' }}</span></summary>
    <div class="admin-fold-body">
    @php($bag = $errors->getBag('marital'))
    <p>現在：{{ $member->profile->marital ?: '沒填' }}。「已婚」只有管理員能設（例如愛的見證通過後），會員自己的選單裡沒有。</p>
    <form method="POST" action="{{ route('admin.members.marital', $member) }}" class="form" novalidate>
        @csrf
        <div class="field">
            <label for="marital-select">改成</label>
            <select id="marital-select" name="marital" required @if ($bag->has('marital')) aria-invalid="true" aria-describedby="marital-select-error" @endif>
                @foreach ($maritalOptions as $o)<option value="{{ $o }}" @selected(old('marital', $member->profile->marital) === $o)>{{ $o }}</option>@endforeach
            </select>
            @if ($bag->has('marital'))<p id="marital-select-error" class="field-error" role="alert">{{ $bag->first('marital') }}</p>@endif
        </div>
        <div class="field">
            <label for="marital-note">說明（可以不填）</label>
            <input id="marital-note" name="note" type="text" maxlength="200" value="{{ old('note') }}"
                   @if ($bag->has('note')) aria-invalid="true" aria-describedby="marital-note-error" @endif>
            @if ($bag->has('note'))<p id="marital-note-error" class="field-error" role="alert">{{ $bag->first('note') }}</p>@endif
        </div>
        <button type="submit" class="button">改婚姻狀況</button>
    </form>
    </div>
</details>
@endif

@unless ($member->deleted_at || $locked)
<details class="admin-fold" id="points-title" @if ($errors->getBag('points')->any()) open @endif>
    <summary><span class="admin-fold-title">加減愛諾積點</span><span class="admin-fold-state">{{ $member->points }} 點</span></summary>
    <div class="admin-fold-body">
    @php($bag = $errors->getBag('points'))
    @if ($member->is(auth()->user()))
    <p class="meta">不能幫自己加減點，請另一位管理員處理。</p>
    @else
    <form method="POST" action="{{ route('admin.members.points', $member) }}" class="form" novalidate>
        @csrf
        <div class="field">
            <label for="points-amount">點數</label>
            <p id="points-amount-hint" class="hint">加點打正數（例如 10），扣點打負數（例如 -10）；一次最多 1000 點。</p>
            <input id="points-amount" name="amount" type="number" min="-1000" max="1000" step="1" value="{{ old('amount') }}" required
                   aria-describedby="points-amount-hint{{ $bag->has('amount') ? ' points-amount-error' : '' }}" @if ($bag->has('amount')) aria-invalid="true" @endif>
            @if ($bag->has('amount'))<p id="points-amount-error" class="field-error" role="alert">{{ $bag->first('amount') }}</p>@endif
        </div>
        <div class="field">
            <label for="points-reason">原因</label>
            <p id="points-reason-hint" class="hint">會員的積點紀錄會看到「管理員調整：（原因）」。</p>
            <input id="points-reason" name="reason" type="text" maxlength="50" value="{{ old('reason') }}" required
                   aria-describedby="points-reason-hint{{ $bag->has('reason') ? ' points-reason-error' : '' }}" @if ($bag->has('reason')) aria-invalid="true" @endif>
            @if ($bag->has('reason'))<p id="points-reason-error" class="field-error" role="alert">{{ $bag->first('reason') }}</p>@endif
        </div>
        <button type="submit" class="button">送出</button>
    </form>
    @endif
    @if ($points->isNotEmpty())
        <h3>最近 10 筆積點紀錄</h3>
        <ul class="plain-list">
            @foreach ($points as $p)
                <li>{{ \Illuminate\Support\Carbon::parse($p->created_at)->shown()->format('Y/n/j') }}　{{ $p->label }}　{{ $p->amount > 0 ? '+' : '' }}{{ $p->amount }}</li>
            @endforeach
        </ul>
    @endif
    </div>
</details>

<details class="admin-fold" id="rename-title" @if ($errors->getBag('rename')->any()) open @endif>
    <summary><span class="admin-fold-title">改暱稱</span><span class="admin-fold-state">{{ $member->name }}</span></summary>
    <div class="admin-fold-body">
    @php($bag = $errors->getBag('rename'))
    <form method="POST" action="{{ route('admin.members.rename', $member) }}" class="form" novalidate>
        @csrf
        <div class="field">
            <label for="rename-name">新暱稱</label>
            <input id="rename-name" name="name" type="text" maxlength="20" value="{{ old('name', $member->name) }}" required
                   @if ($bag->has('name')) aria-invalid="true" aria-describedby="rename-name-error" @endif>
            @if ($bag->has('name'))<p id="rename-name-error" class="field-error" role="alert">{{ $bag->first('name') }}</p>@endif
        </div>
        <button type="submit" class="button">改暱稱</button>
    </form>
    </div>
</details>
@endunless

<details class="admin-fold" id="role-title" @if ($errors->getBag('role')->any()) open @endif>
    <summary><span class="admin-fold-title">管理員權限</span><span class="admin-fold-state">{{ $member->roleLabel() }}</span></summary>
    <div class="admin-fold-body">
    <p>現在：{{ $member->roleLabel() }}{{ $member->is_super_admin ? '（可以設定別人當管理員）' : '' }}。</p>
    @php($rbag = $errors->getBag('role'))
    @if ($rbag->has('change'))<p id="role-change-error" class="field-error" role="alert">{{ $rbag->first('change') }}</p>@endif
    @if (! auth()->user()->is_super_admin)
        <p class="meta">只有最高管理員可以改。</p>
    @elseif ($member->is(auth()->user()))
        <p class="meta">不能改自己的權限，請另一位最高管理員幫忙。</p>
    @elseif (! $member->deleted_at)
        <form method="POST" action="{{ route('admin.members.role', $member) }}" class="review-actions" onsubmit="return confirm('確定要改這位會員的管理員權限嗎？')">
            @csrf
            @if (! $member->is_admin)
                @unless ($member->suspended_at)<button type="submit" name="change" value="admin_on" class="button">設為管理員</button>@endunless
            @else
                @if ($member->is_super_admin)
                    <button type="submit" name="change" value="super_off" class="button button-secondary">取消最高管理員</button>
                @else
                    <button type="submit" name="change" value="super_on" class="button">設為最高管理員</button>
                @endif
                <button type="submit" name="change" value="admin_off" class="button button-secondary">取消管理員</button>
            @endif
        </form>
    @endif
    </div>
</details>

{{-- 2026-11-26 小芯（Asana 1220690700083353）：代為註銷（只有最高管理員；管理員、自己、已註銷的不顯示） --}}
@if (auth()->user()->is_super_admin && ! $member->deleted_at && ! $member->is_admin && ! $member->is(auth()->user()))
<details class="admin-fold" id="delete-title" @if ($errors->getBag('delete')->any()) open @endif>
    <summary><span class="admin-fold-title">代為註銷</span><span class="admin-fold-state">註銷後不能恢復</span></summary>
    <div class="admin-fold-body">
    <p>會員要求刪除帳號時用。會清掉個資、照片、日記、相簿、認證、好友、積點；<strong>會員編號、紙條、禮物、檢舉紀錄留著</strong>。<strong>註銷後不能恢復</strong>。只是暫時不讓他登入，請用上面的「停用／停權」。</p>
    @if ($member->legacy_id && config('loveuno.beta_audit'))
    {{-- 公測期間（新舊站並行）：這裡只清新版；舊站的帳號不會跟著刪（2026-12-03） --}}
    <p class="hint" id="delete-legacy-note"><strong>這位會員是從舊站同步過來的。</strong>在這裡註銷只會清掉新版的資料，之後的同步也不會再把他的資料搬回來；但<strong>舊站的帳號還在</strong>，請記得也到舊站後台刪除。</p>
    @endif
    @php($dbag = $errors->getBag('delete'))
    <form method="POST" action="{{ route('admin.members.delete', $member) }}" class="form" novalidate onsubmit="return confirm('確定要註銷 #{{ $member->id }} 嗎？註銷後不能恢復。')">
        @csrf
        <div class="field">
            <label for="delete-reason">註銷原因</label>
            <p id="delete-reason-hint" class="hint">會留在紀錄裡，也會寄到協會信箱。例如「會員來信要求刪除帳號」。</p>
            <textarea id="delete-reason" name="reason" rows="2" maxlength="1000" required
                      aria-describedby="delete-reason-hint{{ $dbag->has('reason') ? ' delete-reason-error' : '' }}" @if ($dbag->has('reason')) aria-invalid="true" @endif>{{ old('reason') }}</textarea>
            @if ($dbag->has('reason'))<p id="delete-reason-error" class="field-error" role="alert">{{ $dbag->first('reason') }}</p>@endif
        </div>
        <div class="field">
            <label for="delete-confirm-id">再輸入一次會員編號 {{ $member->id }}</label>
            <input id="delete-confirm-id" name="confirm_id" type="text" inputmode="numeric" autocomplete="off" required
                   @if ($dbag->has('confirm_id')) aria-invalid="true" aria-describedby="delete-confirm-id-error" @endif>
            @if ($dbag->has('confirm_id'))<p id="delete-confirm-id-error" class="field-error" role="alert">{{ $dbag->first('confirm_id') }}</p>@endif
        </div>
        <button type="submit" class="button button-secondary">代為註銷</button>
    </form>
    </div>
</details>
@endif

<details class="admin-fold" id="log-title">
    <summary><span class="admin-fold-title">管理紀錄</span><span class="admin-fold-state">{{ $actions->isEmpty() ? '還沒有' : $actions->count() . ' 筆' }}</span></summary>
    <div class="admin-fold-body">
    @if ($actions->isEmpty())
        <p>還沒有。</p>
    @else
        <ul class="plain-list">
            @foreach ($actions as $a)
                <li>{{ $a->created_at->shown()->format('Y/n/j H:i') }}　{{ $a->admin?->name }}　{{ $a->label() }}
                    @switch($a->action)
                        @case('suspend')：{{ $a->detail['reason'] ?? '' }}@break
                        @case('marital')：{{ ($a->detail['from'] ?? '') ?: '沒填' }} → {{ $a->detail['to'] ?? '' }}@if (! empty($a->detail['note']))（{{ $a->detail['note'] }}）@endif @break
                        @case('points')：{{ ($a->detail['amount'] ?? 0) > 0 ? '+' : '' }}{{ $a->detail['amount'] ?? '' }}（{{ $a->detail['reason'] ?? '' }}）@break
                        @case('rename')：{{ $a->detail['from'] ?? '' }} → {{ $a->detail['to'] ?? '' }}@break
                        @case('role')：{{ \App\Models\AdminAction::ROLE_CHANGES[$a->detail['change'] ?? ''] ?? '' }}@break
                        @case('delete')：{{ $a->detail['reason'] ?? '' }}@break
                        @case('content_hide')
                        @case('content_unhide')
                        @case('content_delete')：{{ ['diary' => '日記', 'prayer' => '代禱事項', 'comment' => '留言'][$a->detail['kind'] ?? ''] ?? '內容' }}〈{{ $a->detail['excerpt'] ?? '' }}〉（{{ $a->detail['reason'] ?? '' }}）@break
                    @endswitch
                </li>
            @endforeach
        </ul>
    @endif
    </div>
</details>
</section>
</div>

<div>
@if ($member->profile)
<section aria-labelledby="profile-title">
    <h2 id="profile-title">個人資料</h2>
    <dl class="fact-grid">
        @if ($member->profile->real_name !== '')<div><dt>真實姓名</dt><dd>{{ $member->profile->real_name }}</dd></div>@endif
        @foreach ($member->profile->detailRows() as $label => $value)
            <div @class(['is-long' => mb_strlen((string) $value) > 7])><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
        <div><dt>大頭照</dt><dd>{{ ['approved' => '通過', 'pending' => '待審核', 'rejected' => '沒通過'][$member->profile->photo_status] ?? '沒有' }}</dd></div>
    </dl>
</section>
@endif

<section aria-labelledby="verify-title">
    <h2 id="verify-title">身份認證</h2>
    @if ($member->verifications->isEmpty())
        <p>沒有申請過。</p>
    @else
        <ul class="plain-list">
            @foreach ($member->verifications as $v)
                <li>{{ $v->label() }}：{{ $v->statusLabel() }}</li>
            @endforeach
        </ul>
    @endif
</section>

<section aria-labelledby="count-title">
    <h2 id="count-title">活動</h2>
    <dl class="fact-grid">
        @foreach ($counts as $label => $n)
            <div><dt>{{ $label }}</dt><dd>{{ $n }}</dd></div>
        @endforeach
    </dl>
</section>
</div>
</div>
<script src="{{ asset('js/char-count.js') }}?v={{ $appVersion }}" defer></script>
@endsection
