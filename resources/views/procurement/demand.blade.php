@extends('layout')
@section('title', 'Demand notes')
@section('content')
    @include('procurement.nav')
    <p>Notes that raise or lower expected demand in the reorder forecast. Weather is typed in by staff; no weather service is used.</p>
    <ul>
        @forelse ($list as $e)
            <li>{{ $kinds[$e->kind] }}: {{ $e->label }} · {{ $e->starts_on }} to {{ $e->ends_on }} · {{ $e->factor_bp / 100 }}% of normal demand {{ $e->is_active ? '' : '(off)' }}
                @if ($counter->can('procurement.demand'))<form method="POST" action="{{ route('staff.procurement.demand.toggle', [$counter->branch, $e->id]) }}">@csrf<button type="submit">{{ $e->is_active ? 'Switch off' : 'Switch on' }}</button></form>@endif</li>
        @empty
            <li>None.</li>
        @endforelse
    </ul>
    @if ($counter->can('procurement.demand'))
        <form method="POST" action="{{ route('staff.procurement.demand.add', $counter->branch) }}">@csrf
            <label>Kind <select name="kind">@foreach ($kinds as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
            <label>Label <input name="label" maxlength="80" required></label>
            <label>From <input type="date" name="starts_on" required></label><label>To <input type="date" name="ends_on" required></label>
            <label>Change in demand % (e.g. 20 or -30) <input name="change" inputmode="decimal" required></label>
            <button type="submit">Add note</button>
        </form>
    @endif
@endsection
