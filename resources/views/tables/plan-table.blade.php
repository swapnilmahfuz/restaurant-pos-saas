@php($sides = \App\Domain\Tables\Plan::sides($t))
@foreach (['top', 'bottom', 'left', 'right'] as $side)
    <span class="chairs {{ $side }}" aria-hidden="true">@for ($i = 0; $i < min($sides[$side], 12); $i++)<i></i>@endfor</span>
@endforeach
<span>{{ $t->code }}</span><small>{{ $t->capacity }} {{ $t->capacity === 1 ? 'seat' : 'seats' }}</small>
