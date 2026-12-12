{{-- 紙條的署名時間：今天／昨天 HH:MM，今年寫 12/11（五）HH:MM，更早寫 2025/3/2 21:15。傳入 $at（Carbon）。 --}}
@php($t = $at->shown())
@php($today = now()->shown()->startOfDay())
@php($days = (int) $t->copy()->startOfDay()->diffInDays($today, false))
<time datetime="{{ $at->toIso8601String() }}" title="{{ $t->format('Y-m-d H:i') }}">{{ $days === 0 ? '今天 ' . $t->format('H:i') : ($days === 1 ? '昨天 ' . $t->format('H:i') : ($t->year === $today->year ? $t->format('n/j') . '（' . ['日', '一', '二', '三', '四', '五', '六'][$t->dayOfWeek] . '）' . $t->format('H:i') : $t->format('Y/n/j H:i'))) }}</time>
