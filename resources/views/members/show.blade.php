@extends('layouts.app')

@section('title', $member->name)
@section('main_class', 'wrap wrap-wide')

@section('content')
@include('members.partials.head')
@if (! empty($dialogs))@include('members.partials.dialogs')@endif
{{-- 11/11 熊叔叔選「拿掉，照 Figma」：自己頁面上方那排「會員中心、我的朋友…換封面」小膠囊拿掉；編輯走卡片右上角的鉛筆，其他入口在側邊選單和會員中心 --}}

@if ($iBlocked ?? false)
    <p class="notice" role="status">您已封鎖這位會員，所以看不到對方的檔案和日記，對方也看不到您的。</p>
    <form method="POST" action="{{ route('blocks.destroy', $member) }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="button">解除封鎖</button>
    </form>
    <ul class="danger-links"><li><a href="{{ route('reports.create', $member) }}">檢舉這位會員…</a></li></ul>
@else
@php($p = $member->profile ?? new \App\Models\Profile(['user_id' => $member->id]))
@if (true)
    @include('members.partials.tabs')
    @if (auth()->user()->is_admin && ($p->real_name !== '' || $p->home_phone !== ''))
        <aside class="notice admin-only" aria-label="只有管理員看得到">
            <p>只有管理員看得到：真實姓名 {{ $p->real_name !== '' ? $p->real_name : '（沒填）' }}・住家電話 {{ $p->home_phone !== '' ? $p->home_phone : '（沒填）' }}</p>
        </aside>
    @endif
@endif

@if (! $isMe)
    <ul class="danger-zone danger-links">
        <li><a href="{{ route('blocks.confirm', $member) }}" data-dialog="block">封鎖這位會員…</a></li>
    </ul>
    {{-- 2026-11-30 熊叔叔 TG：封鎖跟送禮物一樣在這頁跳出對話框（Figma 沒有封鎖的設計稿，照送禮對話框的樣式；內容同 blocks/confirm）。
         沒 JS、瀏覽器沒有 <dialog> 就照舊連到確認頁。 --}}
    <dialog id="dlg-block" class="member-dialog airmail" aria-labelledby="dlg-block-title">
        <div class="member-dialog-head">
            <h2 id="dlg-block-title">確定要封鎖 {{ $member->name }} 嗎？</h2>
            <button type="button" class="dialog-close" data-close aria-label="關閉">×</button>
        </div>
        <ul class="member-dialog-notes">
            <li>對方不能再傳紙條給您。您們以前的紙條您還看得到（可以當作檢舉的證據），對方看不到。</li>
            <li>對方看不到您的個人檔案、日記和大頭照，您也看不到對方的。</li>
            <li>對方不會收到通知。之後可以在「會員中心 → 帳號管理」解除封鎖。</li>
        </ul>
        <p>如果對方有騷擾、詐騙等行為，也請<a href="{{ route('reports.create', $member) }}">檢舉這位會員</a>，讓管理員處理。</p>
        <div class="review-actions">
            <form method="POST" action="{{ route('blocks.store', $member) }}">
                @csrf
                <button type="submit" class="button button-secondary">確定封鎖</button>
            </form>
            <form method="dialog"><button type="submit" class="button">不要封鎖</button></form>
        </div>
    </dialog>
    @if (empty($dialogs))<script src="{{ asset('js/member-dialogs.js') }}?v={{ $appVersion }}" defer></script>@endif
@endif
@endif
@endsection
