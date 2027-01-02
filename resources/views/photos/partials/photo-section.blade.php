{{-- 個人大頭貼照片（設計稿 69:5836 自我介紹最上面；熊叔叔 11/6：大頭照不另開一頁，併進自我介紹） --}}
@php($profile = auth()->user()->profile)
<section id="photo-section" class="photo-section" aria-labelledby="photo-title">
<div class="member-head">
    @include('partials.avatar', ['user' => auth()->user(), 'size' => 'lg'])
    <h2 id="photo-title">個人大頭貼照片</h2>
</div>
@if ($profile->photo_review_status === 'pending')
    <div class="photo-review" role="group" aria-labelledby="photo-review-title">
        <img src="{{ route('photos.review', auth()->user()) }}?v={{ $profile->photo_review_at?->timestamp }}" alt="您剛上傳的大頭照" width="96" height="96">
        <div>
            <p id="photo-review-title"><strong>這張正在審核中</strong></p>
            <p>通過以後才會換上去。在那之前，您和其他會員看到的都是{{ $profile->photo_path ? '原本的照片' : '名字的第一個字' }}。</p>
            <form method="POST" action="{{ route('photo.review.cancel') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="link-button">不換了，收回這張</button>
            </form>
        </div>
    </div>
@elseif ($profile->photo_review_status === 'rejected')
    <p class="notice notice-warn" role="status">上一張大頭照沒有通過審核{{ $profile->photo_review_reason !== '' ? '，原因：' . $profile->photo_review_reason : '' }}。{{ $profile->photo_path ? '原本的照片沒有變。' : '' }}請換一張再上傳。</p>
@endif

<form method="POST" action="{{ route('photo.update') }}" enctype="multipart/form-data" class="form" novalidate>
    @csrf
    @include('partials.errors', ['title' => '大頭照' . '沒有上傳成功', 'bag' => 'photo'])
    <div class="field">
        <label for="photo">選一張照片</label>
        <p id="photo-hint" class="hint">JPG、PNG 或 WebP，5MB 以下。會裁成正方形；照片裡的拍攝地點等資訊會被拿掉。</p>
        <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required class="camera-input photo-pick"
               aria-describedby="photo-hint @error('photo', 'photo') photo-error @enderror"
               @error('photo', 'photo') aria-invalid="true" @enderror>
        <label for="photo" class="camera-box photo-box"><img class="photo-box-icon" src="{{ asset('images/brand/camera.svg') }}" alt="" width="32" height="32"><span class="camera-text">點這裡選照片</span></label>
        @error('photo', 'photo')<p id="photo-error" class="field-error">{{ $message }}</p>@enderror
    </div>
    <button type="submit" class="button">上傳</button>
</form>

@if ($profile->photo_path)
    <form method="POST" action="{{ route('photo.destroy') }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="link-button">刪掉目前的{{ '大頭照' }}</button>
    </form>
@endif

</section>
