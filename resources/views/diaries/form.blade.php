@extends('layouts.app')

@section('title', $diary->exists ? '修改心情日記' : ($diary->is_prayer ? '寫代禱事項' : '寫心情日記'))

@section('content')
<h1>{{ $diary->exists ? '修改心情日記' : ($diary->is_prayer ? '寫代禱事項' : '寫心情日記') }}</h1>

@unless ($diary->exists)
    @if (! empty($draft))
        <div class="draft-note" role="note">
            <p>已經帶入您今天 {{ $draft->updated_at->format('H:i') }} 自動存的草稿。草稿只有您自己看得到，今天半夜 12 點前沒有發佈會自動清掉。</p>
            <form method="POST" action="{{ route('diaries.draft.destroy') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="kind" value="{{ $draft->kind }}">
                <button type="submit" class="link-button">丟掉草稿，重新寫</button>
            </form>
        </div>
    @else
        <p class="hint draft-hint">寫到一半會自動存成草稿（照片不會存），只有您自己看得到，只留到今天半夜 12 點。</p>
    @endif
@endunless

<form method="POST" action="{{ $diary->exists ? route('diaries.update', $diary) : route('diaries.store') }}" class="form form-wide diary-form" enctype="multipart/form-data" novalidate
      @unless ($diary->exists) data-autosave="{{ route('diaries.draft.patch') }}" data-autosave-whole data-autosave-keep-submit data-autosave-saved="草稿已自動存好" data-autosave-delay="3000" data-autosave-quiet="draft-status" @endunless>
    @csrf
    @unless ($diary->exists)<input type="hidden" name="draft_token" value="{{ $draftToken ?? '' }}">@endunless
    @if ($diary->exists) @method('PUT') @endif
    @include('partials.errors', ['title' => '日記還沒存好'])

    @include('diaries.partials.form-fields')
    @if ($diary->exists && $diary->image_path)
        <div class="field">
            <img class="diary-image diary-image-thumb" src="{{ \App\Support\PhotoUrl::diary($diary, auth()->user(), true) }}" alt="目前附的照片">
            <p class="hint">選一張新的就會換掉這張。</p>
            <div class="field-check">
                <input id="remove_image" name="remove_image" type="checkbox" value="1">
                <label for="remove_image">拿掉這張照片</label>
            </div>
        </div>
    @endif

    @include('diaries.partials.visibility-field')

    @unless ($diary->exists)<p id="draft-status" class="hint draft-status" hidden></p>@endunless
    <button type="submit" class="button pill-submit">{{ $diary->exists ? '存檔' : '發佈' }}</button>
</form>
<script src="{{ asset('js/write-dialog.js') }}?v={{ $appVersion }}" defer></script>
<script src="{{ asset('js/emoji-picker.js') }}?v={{ $appVersion }}" defer></script>

@if ($diary->exists)
    <ul class="rel-actions danger-zone"><li><a href="{{ route('diaries.delete', $diary) }}"><img class="badge-icon" src="{{ asset('images/brand/trash-badge.svg') }}?v={{ $appVersion }}" alt="" width="24" height="24"><span>刪掉這篇日記</span></a></li></ul>
@endif
@endsection
