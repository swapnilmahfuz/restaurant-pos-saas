@extends('layout')
@section('title', 'Suppliers')
@section('content')
    @include('procurement.nav')
    <ul>
        @forelse ($suppliers as $s)
            <li><a href="{{ route('staff.procurement.supplier', [$counter->branch, $s->id]) }}">{{ $s->name }}</a>@unless ($s->is_active) (inactive)@endunless @if ($s->phone) · {{ $s->phone }}@endif</li>
        @empty
            <li>No suppliers yet.</li>
        @endforelse
    </ul>
    @if ($counter->can('procurement.suppliers'))
        <section><h2>New supplier</h2>
            <form method="POST" action="{{ route('staff.procurement.suppliers.save', $counter->branch) }}">@csrf
                <label>Name <input name="name" maxlength="80" required></label><label>Phone <input name="phone" maxlength="25"></label><label>Notes <input name="notes" maxlength="250"></label>
                <button type="submit">Add supplier</button>
            </form></section>
    @endif
@endsection
