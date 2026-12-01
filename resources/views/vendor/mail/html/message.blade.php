<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer：愛諾園是誰辦的、怎麼聯絡（熊叔叔 2026-12-01 通知信套愛諾園樣式）。各封信自己的「怎麼關通知」寫在內文，這裡不重複。 --}}
<x-slot:footer>
<x-mail::footer>
[愛諾園]({{ config('app.url') }})｜華人基督徒交友平台

社團法人中華基督教網路發展協會（CCNDA）　[聯絡我們]({{ rtrim(config('app.url'), '/') }}/contact)

這封信是系統自動寄出的，請不要直接回覆。
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
