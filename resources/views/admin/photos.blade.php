@extends('layouts.app')

@section('title', '審核照片')

@section('content')
<h1>審核大頭照</h1>
<p class="meta" role="status">待審核 {{ $pending->count() }} 張</p>
<p class="hint">還沒審的照片不會出現在站上。通過就換上去；不通過就維持原本的照片，原本沒有照片的顯示名字第一個字。</p>
@if ($pending->isEmpty())
    <p>目前沒有要審核的大頭照。</p>
@else
    <ul class="review-list">
        @foreach ($pending as $p)
            @php($bag = $errors->getBag('p' . $p->user_id))
            <li class="review-item">
                <img src="{{ route('photos.review', $p->user) }}?v={{ $p->photo_review_at?->timestamp }}" alt="{{ $p->user->name }} 新上傳的大頭照" class="review-photo" width="160" height="160">
                <div>
                    <p class="member-name"><a href="{{ route('members.show', $p->user) }}">{{ $p->user->name }}</a></p>
                    <p class="meta">上傳時間 {{ $p->photo_review_at?->shown()->format('Y/n/j H:i') }}</p>
                    <div class="review-now">@include('partials.avatar', ['user' => $p->user, 'size' => 'sm'])<span>站上現在顯示的</span></div>
                    <form method="POST" action="{{ route('admin.photos.decide', $p) }}" class="form" novalidate>
                        @csrf
                        <input type="hidden" name="photo" value="{{ $p->photo_review_path }}">
                        @foreach (['decision', 'photo'] as $f)
                            @if ($bag->has($f))<p class="field-error" role="alert">{{ $bag->first($f) }}</p>@endif
                        @endforeach
                        <div class="field">
                            <label for="reason-{{ $p->user_id }}">不通過的理由（按「不通過」才要選；會員看得到）</label>
                            <select id="reason-{{ $p->user_id }}" name="reason" @if ($bag->has('reason')) aria-invalid="true" aria-describedby="reason-{{ $p->user_id }}-error" @endif>
                                <option value="">請選擇</option>
                                @foreach (\App\Models\Profile::PHOTO_REJECT_REASONS as $r)
                                    <option value="{{ $r }}">{{ $r }}</option>
                                @endforeach
                            </select>
                            @if ($bag->has('reason'))<p id="reason-{{ $p->user_id }}-error" class="field-error" role="alert">{{ $bag->first('reason') }}</p>@endif
                        </div>
                        <div class="review-actions">
                            <button type="submit" name="decision" value="approve" class="button">通過<span class="visually-hidden" data-no-ui-terms>（{{ $p->user->name }}）</span></button>
                            <button type="submit" name="decision" value="reject" class="button button-secondary">不通過<span class="visually-hidden" data-no-ui-terms>（{{ $p->user->name }}）</span></button>
                        </div>
                    </form>
                </div>
            </li>
        @endforeach
    </ul>
@endif

@endsection
