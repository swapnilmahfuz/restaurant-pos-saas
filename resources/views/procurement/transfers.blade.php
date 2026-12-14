@extends('layout')
@section('title', 'Transfers')
@section('content')
    @include('procurement.nav')
    <ul>
        @forelse ($list as $t)
            <li><a href="{{ route('staff.procurement.transfer', [$counter->branch, $t->id]) }}">TR-{{ $t->id }}</a> · {{ $t->from_name }} → {{ $t->to_name }} · {{ ucfirst($t->status) }}</li>
        @empty
            <li>No transfers.</li>
        @endforelse
    </ul>
    @if ($counter->can('procurement.transfer') && $destinations->isNotEmpty())
        <section><h2>Send stock to another branch</h2>
            <form method="POST" action="{{ route('staff.procurement.transfers.send', $counter->branch) }}">@csrf
                <label>To <select name="to">@foreach ($destinations as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select></label>
                <label>Note <input name="note" maxlength="250"></label>
                @foreach ($ingredients as $i)
                    <div><label>{{ $i->name }} <input name="lines[{{ $i->id }}][quantity]" inputmode="decimal"></label>
                        <input type="hidden" name="lines[{{ $i->id }}][ingredient_id]" value="{{ $i->id }}">
                        <select name="lines[{{ $i->id }}][unit]" aria-label="Unit">@foreach (array_keys(array_filter($units, fn ($u) => $u[0] === $i->base_unit)) as $code)<option>{{ $code }}</option>@endforeach</select></div>
                @endforeach
                <button type="submit">Send transfer</button>
            </form></section>
    @endif
@endsection
