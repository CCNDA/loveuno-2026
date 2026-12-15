{{-- 日記卡片下面的互動列（設計稿 DiaryWall：禱告圖示＋人數、留言圖示＋則數）。
     $d 要先用 Diary::withInteractions() 查（prayers_count、amens_count、comments_count、prayed_by_me）。
     $from：wall／list／show，按完回到哪一頁；$page：列表第幾頁。 --}}
<div class="diary-actions">
    {{-- 代禱事項是「為你禱告」、心情日記是「阿們」（熊叔叔 11/24 甲：心情日記也加回阿們） --}}
    {{-- 自己的日記：這顆不是按阿們，是去看「誰按了」的名單（熊叔叔 2026-12-05「本人日記按阿們是顯示誰按」）；名單在單篇頁、只有作者看得到 --}}
    @if ($d->isOwnedBy(auth()->user()))
    <a class="action-button" href="{{ route('diaries.show', $d) }}#amens">
        <img src="{{ asset('images/brand/pray.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24">
        <span>{{ $d->is_prayer ? '為你禱告' : '阿們' }}</span>
        <span class="action-count">{{ $d->amens_count }}<span class="visually-hidden">{{ $d->is_prayer ? ' 人禱告' : ' 人說阿們' }}，看是誰</span></span>
    </a>
    @else
    {{-- data-allow-resubmit：這張表單由 pray-inline.js 用 fetch 送、自己防連按。不加的話防重複送出（once.js）會先把按鈕換成「送出中…」鎖 8 秒，
         圖示和人數被蓋掉、8 秒內按不了（12/15 改版會議涵萱、熊叔叔「阿們要帶人數」「陌生人按不了」，小芯在測試站重現） --}}
    <form method="POST" action="{{ route('diaries.pray', $d) }}" data-pray-inline data-allow-resubmit>
        @csrf
        <input type="hidden" name="from" value="{{ $from }}">
        @if ($from === 'wall')@include('diaries.partials.wall-filter-inputs')@endif
        @if (($page ?? 1) > 1)<input type="hidden" name="page" value="{{ $page }}">@endif
        <button type="submit" class="action-button{{ $d->prayed_by_me ? ' is-on' : '' }}" aria-pressed="{{ $d->prayed_by_me ? 'true' : 'false' }}">
            <img src="{{ asset('images/brand/pray.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24">
            <span>{{ $d->is_prayer ? '為你禱告' : '阿們' }}</span>
            <span class="action-count"><span data-pray-count>{{ $d->prayers_count }}</span><span class="visually-hidden">{{ $d->is_prayer ? ' 人禱告' : ' 人說阿們' }}</span></span>
        </button>
    </form>
    @endif
    {{-- 心情日記牆上有留言時，這顆是開關（展開／收起卡片上的留言）；沒有 JS 或不在心情日記牆時，是連到單篇日記頁的連結 --}}
    @php($toggle = in_array($from, ['wall', 'member'], true) && $d->relationLoaded('comments') && $d->comments->isNotEmpty())
    {{-- 展開的兩種情況：剛留言被擋（有錯誤）、剛留言成功（session comments_open 是這一篇） --}}
    @php($opened = $toggle && ($errors->getBag('comment' . $d->id)->has('body') || (int) session('comments_open') === $d->id))
    <a class="action-button{{ $opened ? ' is-on' : '' }}" href="{{ route('diaries.show', $d) }}#comments-title"
       @if ($toggle) role="button" data-comments-toggle aria-controls="wall-comments-list-{{ $d->id }}" aria-expanded="{{ $opened ? 'true' : 'false' }}" @endif>
        <img src="{{ asset('images/brand/comment.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24">
        <span>留言</span>
        <span class="action-count">{{ $d->comments_count }}<span class="visually-hidden"> 則</span></span>
    </a>
</div>
