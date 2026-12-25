@extends('layouts.app')

@section('title', '交友條件')

@section('content')
@php($onboarding = ! \App\Support\Onboarding::done(auth()->user()))
@if ($onboarding)
    {{-- 開通流程最後一步（熊叔叔 12/23）：不顯示會員中心分頁（其他頁進不去），改顯示開通三步 --}}
    <h1>最後一步：設定交友條件就開通了</h1>
    @include('partials.onboarding-steps', ['step' => 3, 'sub' => 3])
@else
@include('center.tabs', ['current' => 'preferences'])
@endif

{{-- 照設計稿「交友條件_M」（Figma 396:8860）的欄位和順序。設計稿每欄標必填，新版沒填就是「不拘」（11/4 決定：存過一次就算設了）。
     「想認識」設計稿沒有：照個人資料的性別配異性（熊叔叔 2026-11-05 TG）。 --}}
@php($opposite = ['男' => '姊妹', '女' => '弟兄'][$profile->gender ?? ''] ?? null)
<h2>交友條件</h2>
<p class="hint">「認識朋友」和首頁的好友推薦，會照這裡的條件列出對象；沒選的就是不拘。
    @if ($opposite)想認識的對象：依您個人資料的性別，列出<strong>{{ $opposite }}</strong>。@else請先到<a href="{{ route('profile.edit') }}">個人資料</a>填性別，才知道要幫您列出弟兄還是姊妹。@endif</p>

<form method="POST" action="{{ route('center.preferences.update') }}" class="form form-grid pref-form" novalidate
      data-autosave="{{ route('center.preferences.patch') }}" data-autosave-whole @if ($onboarding) data-autosave-keep-submit @endif>
    {{-- 開通流程中要留著「完成，開通帳號」鈕（自動存檔的表單平常會把存檔鈕藏起來；按了才開通） --}}
    @csrf
    @method('PUT')
    @include('partials.errors', ['title' => '交友條件還沒存好'])

    @foreach ([['age', '對象年齡', '歲', 18, 99], ['height', '對象身高（cm）', '', 120, 230], ['weight', '對象體重（kg）', '', 30, 200]] as [$k, $label, $unit, $lo, $hi])
        @if ($k === 'age')
            @include('center.partials.pref-range', compact('k', 'label', 'unit', 'lo', 'hi'))

            <div class="field">
                <label for="pref_marital">婚姻狀態</label>
                <select id="pref_marital" name="pref_marital" aria-describedby="pref_marital-hint">
                    <option value="">不拘</option>
                    @foreach (\App\Support\ProfileOptions::MARITAL as $v)
                        <option value="{{ $v }}" @selected(old('pref_marital', $profile->pref_marital) === $v)>{{ $v }}</option>
                    @endforeach
                </select>
                <p id="pref_marital-hint" class="hint">此欄不會顯示於交友檔案。</p>
            </div>

            <div class="field">
                <label for="pref_faith">對象信仰</label>
                <select id="pref_faith" name="pref_faith">
                    <option value="">不拘</option>
                    @foreach (\App\Support\ProfileOptions::FAITH as $v)
                        <option value="{{ $v }}" @selected(old('pref_faith', $profile->pref_faith) === $v)>{{ $v }}</option>
                    @endforeach
                </select>
            </div>

            <div class="field">
                <label for="pref_place">居住地區</label>
                <select id="pref_place" name="pref_place">
                    <option value="">不拘</option>
                    @foreach ($places as $pl)
                        <option value="{{ $pl }}" @selected(old('pref_place', $profile->pref_place) === $pl)>{{ $pl }}</option>
                    @endforeach
                </select>
            </div>
        @else
            @include('center.partials.pref-range', compact('k', 'label', 'unit', 'lo', 'hi'))
        @endif
    @endforeach
    {{-- 熊叔叔 2026-11-30 TG：可以設定要不要有頭像。勾了，好友推薦和認識朋友只列出有大頭照（已通過審核）的人 --}}
    <div class="field field-check">
        <input id="pref_has_photo" name="pref_has_photo" type="checkbox" value="1" @checked($errors->any() ? old('pref_has_photo') : $profile->pref_has_photo)>
        <label for="pref_has_photo">只認識有大頭照的人</label>
    </div>
    {{-- 熊叔叔 2026-12-25 TG：新會員符合交友條件時主動寄通知信，交友這邊要有開關。每週最多一封（members:match-mail） --}}
    <div class="field field-check">
        <input id="notify_match" name="notify_match" type="checkbox" value="1" aria-describedby="notify_match-hint" @checked($errors->any() ? old('notify_match') : auth()->user()->notify_match)>
        <label for="notify_match">新朋友配對通知</label>
        <p id="notify_match-hint" class="hint">有符合交友條件的新朋友加入時，每週最多寄一封 Email 告訴您。</p>
    </div>

    @if ($onboarding)
        <p class="hint">每一項都看過、設好之後，按下面的按鈕就完成開通（沒選的就是不拘，之後在「會員中心 › 交友條件」隨時可以改）。</p>
        <button type="submit" class="button">完成，開通帳號</button>
    @else
        <button type="submit" class="button">存檔</button>
    @endif
</form>
@endsection
