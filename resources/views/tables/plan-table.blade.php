@php($top = intdiv($t->capacity + 1, 2))
<span class="chairs top" aria-hidden="true">@for ($i = 0; $i < min($top, 6); $i++)<i></i>@endfor</span>
<span>{{ $t->code }}</span><small>{{ $t->capacity }} seats</small>
<span class="chairs bottom" aria-hidden="true">@for ($i = 0; $i < min($t->capacity - $top, 6); $i++)<i></i>@endfor</span>
