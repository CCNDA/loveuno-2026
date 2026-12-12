{{-- 表單錯誤摘要：每一條連到對應的欄位（id 跟欄位名稱一樣；$fieldPrefix 是 id 前綴，可省略）
     $bag：只看這一組錯誤（同一頁有兩個表單時用，例：自我介紹頁裡的大頭照 bag=photo），省略＝預設那組 --}}
@php($eb = isset($bag) ? $errors->getBag($bag) : $errors)
@if ($eb->any())
    <div class="error-summary" role="alert" aria-labelledby="{{ $fieldPrefix ?? '' }}error-title">
        <h2 id="{{ $fieldPrefix ?? '' }}error-title">{{ $title ?? '還有地方要改' }}</h2>
        <ul>
            @foreach ($eb->messages() as $field => $messages)
                @foreach ($messages as $message)
                    {{-- hobbies.0 這種陣列欄位的錯誤，連到整組（id="hobbies"） --}}
                    <li><a href="#{{ ($fieldPrefix ?? '') . \Illuminate\Support\Str::before($field, '.') }}">{{ $message }}</a></li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
