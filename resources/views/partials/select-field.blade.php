{{-- 一個下拉選單欄位。$name、$label、$options（[值 => 顯示] 或 [值,...]；要分組用 [組名 => [值 => 顯示]]）、$value、$hint（可省略）、$fieldPrefix（id 前綴，可省略）、
    $aliases（可省略，[組名 => [[值, 顯示], …]]：跟組裡別項同一個值、換個名字再列一次；預設選的一律是 $options 那一項） --}}
@php
    $opts = array_is_list($options) ? array_combine($options, $options) : $options;
    $current = (string) old($name, $value ?? '');
    $fid = ($fieldPrefix ?? '') . $name;
    $desc = trim((isset($hint) && $hint ? $fid . '-hint' : '') . ($errors->has($name) ? ' ' . $fid . '-error' : ''));
@endphp
<div class="field">
    <label data-ui-terms for="{{ $fid }}">{{ $label }}</label>
    @if (isset($hint) && $hint)<p id="{{ $fid }}-hint" class="hint">{{ $hint }}</p>@endif
    <select id="{{ $fid }}" name="{{ $name }}" @if (! empty($required)) required @endif @if ($desc !== '') aria-describedby="{{ $desc }}" @endif @error($name) aria-invalid="true" @enderror>
        <option value="">請選擇</option>
        @foreach ($opts as $v => $text)
            @if (is_array($text))
                <optgroup label="{{ $v }}">
                    @foreach ($text as $gv => $gtext)
                        <option value="{{ $gv }}" @selected($current === (string) $gv)>{{ $gtext }}</option>
                    @endforeach
                    @foreach ($aliases[$v] ?? [] as [$av, $atext])
                        <option value="{{ $av }}">{{ $atext }}</option>
                    @endforeach
                </optgroup>
            @else
                <option value="{{ $v }}" @selected($current === (string) $v)>{{ $text }}</option>
            @endif
        @endforeach
    </select>
    @error($name)<p id="{{ $fid }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
