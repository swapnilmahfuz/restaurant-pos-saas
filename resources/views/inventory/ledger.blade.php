@extends('layout')
@section('title', 'Stock ledger')
@section('content')
    @include('inventory.nav')
    <form method="GET" class="filters">
        <label>Ingredient <select name="ingredient"><option value="">All</option>@foreach ($ingredients as $i)<option value="{{ $i->id }}" @selected($filter === $i->id)>{{ $i->name }}</option>@endforeach</select></label>
        <button type="submit">Show</button>
    </form>
    <table>
        <thead><tr><th>Time</th><th>Ingredient</th><th>Kind</th><th>Quantity</th><th>Details</th><th>By</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->created_at, 'UTC')->setTimezone('Asia/Dhaka')->format('d M H:i') }}</td><td>{{ $row->ingredient }}</td><td>{{ ucfirst($row->kind) }}</td>
                    <td>{{ \App\Domain\Inventory\Units::show((int) $row->quantity_milli, $row->base_unit) }}</td>
                    <td>{{ $row->reason }}@if ($row->reference) · {{ $row->reference }}@endif @if ($row->order_id) · order {{ $row->order_id }}@endif</td><td>{{ $row->staff_name ?? 'System' }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No movements yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('pos.pages', ['pages' => $rows])
@endsection
