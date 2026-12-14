@extends('layout')
@section('title', 'Reservations · '.$counter->branch->name)
@section('content')
    @include('reservations.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <form method="GET" class="filters">
        <label>Date <input type="date" name="date" value="{{ $date }}"></label>
        <button type="submit">Show</button>
    </form>
    <table>
        <thead><tr><th>Time</th><th>Guest</th><th>Party</th><th>Table</th><th>Status</th><th>Advance held</th></tr></thead>
        <tbody>
            @forelse ($list as $row)
                <tr>
                    <td>{{ substr($row->starts_at, 11, 5) }}–{{ substr($row->ends_at, 11, 5) }}</td>
                    <td><a href="{{ route('staff.reservations.show', [$counter->branch, $row->id]) }}">{{ $row->name }}</a>@if ($row->phone) · {{ $row->phone }}@endif</td>
                    <td>{{ $row->party_size }}</td><td>{{ $row->table_code }}</td><td>{{ $statuses[$row->status] }}</td>
                    <td>{{ $row->amount_minor === null ? '—' : $m((int) $row->amount_minor - (int) $row->applied_minor - (int) $row->refunded_minor - (int) $row->forfeited_minor) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No reservations on this day.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->can('reservations.manage'))
        <section>
            <h2>New reservation</h2>
            @if ($tables->isEmpty())
                <p>Add an active table first (Tables).</p>
            @else
                <form method="POST" action="{{ route('staff.reservations.store', $counter->branch) }}">
                    @csrf
                    @include('reservations.form')
                    <p><small>Each booking holds the table for {{ $counter->branch->reservation_minutes }} minutes. Overlapping bookings for the same table are refused.</small></p>
                    <button type="submit">Save reservation</button>
                </form>
            @endif
        </section>
    @endif
@endsection
