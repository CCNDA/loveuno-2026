{{-- 個人相簿（設計稿 PagePersonalAlbum，上限 9 張）：上傳就公開（10/29 起不用審核）。$album 由 MemberController 給。
     點照片在同一頁放大（zoom.js 的 data-zoom-href）；不開新視窗——手機 App 內建瀏覽器會變成關不掉的彈出視窗（公測回饋 2026-12-04） --}}
@if ($album->isEmpty())
    <p>相簿還沒有照片。@if ($isMe) <a href="{{ route('album.edit') }}">放照片進相簿</a>@endif</p>
@else
    <ul class="album-grid">
        @foreach ($album as $i => $ph)
            <li class="album-item">
                <a href="{{ \App\Support\PhotoUrl::album($ph, auth()->user(), false) }}" data-zoom-href data-zoom-group="album">
                    <img src="{{ \App\Support\PhotoUrl::album($ph, auth()->user(), true) }}" alt="{{ $member->name }} 的相簿第 {{ $i + 1 }} 張（點了放大看）" loading="lazy">
                </a>
            </li>
        @endforeach
    </ul>
    @if ($isMe)<p><a href="{{ route('album.edit') }}">管理我的相簿</a></p>@endif
@endif
