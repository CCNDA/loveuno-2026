{{-- 愛的見證卡片（設計稿 PageWelcome LoveStory）：照片、標題、前 90 字。$story --}}
<li class="story-card">
    @if ($story->photo_path)
        {{-- 列表照片維持裁切；點了在同頁放大看完整原圖（zoom.js 照片模式：整張縮進螢幕、Esc／點外面關；12/8 公測會議決議） --}}
        {{-- 照片網址直接給 R2，不經 PHP（12/15 會議三-11）；合併時保留 main 的放大連結 --}}
        @php($storyPhotoUrl = \App\Support\PhotoUrl::story($story, auth()->user()))
        <a class="story-img-link" href="{{ $storyPhotoUrl }}" data-zoom-href aria-label="放大看「{{ $story->title }}」的完整照片"><img src="{{ $storyPhotoUrl }}" alt="" width="400" height="260" loading="lazy" style="{{ $story->photoFocusStyle() }}" class="story-img"></a>
    @endif
    <h3><a href="{{ route('love-stories.show', $story) }}">{{ $story->title }}</a></h3>
    @if ($story->approved_at)<p class="story-date"><time datetime="{{ $story->approved_at->toDateString() }}">{{ $story->approved_at->format('Y/m/d') }}</time></p>@endif
    <p class="story-excerpt">{{ $story->excerpt() }}</p>
</li>
