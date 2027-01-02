@extends('layouts.app')

@section('title', '會員管理：' . $member->name)

@section('content')
<h1>{{ $member->name }}（#{{ $member->id }}）</h1>
<ul class="rel-actions admin-member-links">
    <li><a href="{{ route('admin.members') }}">@include('partials.icon', ['name' => 'back'])<span>回會員管理</span></a></li>
    @unless ($member->deleted_at)<li><a href="{{ route('members.show', $member) }}">@include('partials.icon', ['name' => 'person'])<span>看他的會員檔案</span></a></li>@endunless
</ul>

<section aria-labelledby="basic-title">
    <h2 id="basic-title">帳號</h2>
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
</section>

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
</section>

@if ($member->profile)
<section aria-labelledby="profile-title">
    <h2 id="profile-title">個人資料</h2>
    <dl class="report-meta">
        @if ($member->profile->real_name !== '')<dt>真實姓名</dt><dd>{{ $member->profile->real_name }}</dd>@endif
        @foreach ($member->profile->detailRows() as $label => $value)
            <dt>{{ $label }}</dt><dd>{{ $value }}</dd>
        @endforeach
        <dt>大頭照</dt><dd>{{ ['approved' => '通過', 'pending' => '待審核', 'rejected' => '沒通過'][$member->profile->photo_status] ?? '沒有' }}</dd>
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
    <dl class="report-meta">
        @foreach ($counts as $label => $n)
            <dt>{{ $label }}</dt><dd>{{ $n }}</dd>
        @endforeach
    </dl>
</section>

@unless ($member->deleted_at)
<section aria-labelledby="phone-title">
    <h2 id="phone-title">手機認證</h2>
    @php($phoneOk = $member->phone_verified_at !== null && $member->phone_verified_at->gte(\App\Support\Phone::cutoff()))
    @php($phoneSwap = $phoneOk && $phoneToApprove !== null)
    @if ($phoneOk)
        <p>已認證（{{ $member->phone_verified_at->shown()->format('Y/n/j') }}@if ($member->phone_manual_at)，管理員手動通過@endif）。@if ($phoneSwap)他想換成：{{ $member->phone_pending }}（這個國家不寄簡訊，要人工核對）。@endif</p>
    @endif
    @if ($member->phone_taken_at)
        <p class="hint">他最近一次填的號碼已經用在別的帳號，被擋下來：{{ $member->phone_taken_at->shown()->format('Y/n/j H:i') }}（+{{ $member->phone_taken_country }}）。</p>
    @endif
    @if (! $phoneOk || $phoneSwap)
        @php($pbag = $errors->getBag('phone'))
        @unless ($phoneOk)
            <p>{{ $member->phone_verified_at ? '認證已經過期。' : '還沒認證。' }}@if ($phoneToApprove === '')他還沒填過號碼，請他先到認證頁填。@elseif ($phoneToApprove === $member->phone)之前認證過的號碼：{{ $member->phone }}。@else會員在認證頁填的號碼：{{ $phoneToApprove }}。@if ($member->phone)（以前認證過的是 {{ $member->phone }}，通過後會換成新填的。）@endif @endif</p>
        @endunless
        @if ($phoneOwner ?? null)
            <p class="notice" role="note">注意：這個號碼已經是別的帳號認證過的（<a href="{{ route('admin.members.show', $phoneOwner) }}">#{{ $phoneOwner->id }} {{ $phoneOwner->name }}</a>）。一支手機只能用在一個帳號，所以不能手動通過。請先確認是不是同一個人開了兩個帳號。</p>
        @endif
        <p class="hint">收不到簡訊的會員才用手動通過：請先確認是本人——會員要用「要認證的那支手機」傳 WhatsApp 或簡訊來，來訊號碼跟他在認證頁填的號碼一樣才通過；對不上的，請他到認證頁重新填。寫信來的也一樣，要請他用那支手機傳訊息來；信裡寫的資料不能證明手機在他手上。真的傳不了的，先不要通過，提出來討論。</p>
        @if ($phoneToApprove !== '' && ! ($phoneOwner ?? null))
        <form method="POST" action="{{ route('admin.members.phone-verify', $member) }}" class="form" novalidate onsubmit="return confirm('確定要手動通過這位會員的手機認證嗎？')">
            @csrf
            <input type="hidden" name="phone" value="{{ $phoneToApprove }}">
            <div class="field">
                <label for="phone-note">怎麼核對的（必填，只有後台看得到）</label>
                <input id="phone-note" name="note" type="text" maxlength="200" required value="{{ old('note') }}" placeholder="例：12/2 來訊號碼與認證頁填的相同"
                       @if ($pbag->has('note')) aria-invalid="true" aria-describedby="phone-note-error" @endif>
                @if ($pbag->has('note'))<p id="phone-note-error" class="field-error">{{ $pbag->first('note') }}</p>@endif
            </div>
            <button type="submit" class="button">手動通過手機認證</button>
        </form>
        @endif
    @endif
</section>
@endunless

@if ($member->legacy_dormant_hidden)
    {{-- 舊站兩年沒登入關閉、還沒回新版登入（熊叔叔 2026-12-07 TG 甲） --}}
    <p class="hint">久未登入（舊站兩年沒登入，帳號被關閉），暫時對其他會員隱藏：不出現在列表、推薦，個人頁別人打不開。他本人登入後就會重新出現。</p>
@endif
@if ($member->legacy_profile_hidden)
    {{-- 舊站交友檔案沒完成或本人關閉（熊叔叔 2026-12-12 TG 甲） --}}
    <p class="hint">舊站交友檔案沒完成或本人關閉了，跟舊站一樣對其他會員隱藏：不出現在列表、推薦、好友，個人頁別人打不開。他在舊站把檔案填完或按「開啟檔案」，下次同步就會出現；舊站「沒填完」的，在新版把基本資料填完也會出現（本人關閉的不會）。</p>
@endif

@unless ($member->deleted_at || $member->is_admin)
<section aria-labelledby="suspend-title">
    <h2 id="suspend-title">停用／停權</h2>
    @if ($member->suspended_at)
        @php($kindLabel = $member->isOnHold() ? '停用' : '停權')
        <p>{{ $kindLabel }}中{{ $member->isOnHold() ? '（帳號有問題）' : '' }}，原因：{{ $member->suspended_reason !== '' ? $member->suspended_reason : '（沒有記錄）' }}。解除後就可以登入，別人也看得到他（如果{{ $kindLabel }}前他自己沒有暫停帳號）。</p>
        @if ($member->legacyBlocked())
            {{-- 舊站還停著：這裡不給解除（解了會被同步停回去；熊叔叔 2026-12-02 選乙） --}}
            <p class="hint">這是從舊站同步過來的狀態，舊站那邊還停著。公測期間請到舊站後台解除，大約 15 分鐘內會同步過來；這裡不能解除。</p>
        @else
            <form method="POST" action="{{ route('admin.members.unsuspend', $member) }}" onsubmit="return confirm('確定要解除這位會員的{{ $kindLabel }}嗎？')">
                @csrf
                <button type="submit" class="button">解除{{ $kindLabel }}</button>
            </form>
        @endif
    @else
        @php($bag = $errors->getBag('suspend'))
        <p>兩種都是：不能登入（已經登入的會被登出）、別人看不到他的檔案和日記、不能傳紙條或送禮物給他。資料都留著，之後可以解除。差別在顯示的文字。</p>
        @if ($member->legacy_id)
            <p class="hint">公測期間新舊站並行：在這裡停用／停權<strong>不會</strong>寫回舊站，他還是可以登入舊站。要兩邊都停，請到舊站後台「會員搜尋」操作，15 分鐘內會同步到這裡。</p>
        @endif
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
</section>
@endunless

@php($locked = $member->is_super_admin && ! auth()->user()->is_super_admin) {{-- 熊叔叔 11/2：最高管理員的資料只有最高管理員能改 --}}
@if ($locked)
<p class="meta">這位是最高管理員，婚姻狀況、積點、暱稱只有最高管理員能改。</p>
@endif
@if ($member->profile && ! $member->deleted_at && ! $locked)
<section aria-labelledby="marital-title">
    <h2 id="marital-title">婚姻狀況</h2>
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
</section>
@endif

@unless ($member->deleted_at || $locked)
<section aria-labelledby="points-title">
    <h2 id="points-title">加減愛諾積點</h2>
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
</section>

<section aria-labelledby="rename-title">
    <h2 id="rename-title">改暱稱</h2>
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
</section>
@endunless

<section aria-labelledby="role-title">
    <h2 id="role-title">管理員權限</h2>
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
</section>

{{-- 2026-11-26 小芯（Asana 1220690700083353）：代為註銷（只有最高管理員；管理員、自己、已註銷的不顯示） --}}
@if (auth()->user()->is_super_admin && ! $member->deleted_at && ! $member->is_admin && ! $member->is(auth()->user()))
<section aria-labelledby="delete-title">
    <h2 id="delete-title">代為註銷</h2>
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
</section>
@endif

<section aria-labelledby="log-title">
    <h2 id="log-title">管理紀錄</h2>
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
</section>
<script src="{{ asset('js/char-count.js') }}?v={{ $appVersion }}" defer></script>
@endsection
