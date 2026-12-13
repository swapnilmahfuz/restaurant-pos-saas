@extends('layout')
@section('title', 'Purchase orders')
@section('content')
    @include('procurement.nav')
    <table><thead><tr><th>Order</th><th>Supplier</th><th>Status</th><th>Expected</th></tr></thead><tbody>
        @forelse ($list as $o)
            <tr><td><a href="{{ route('staff.procurement.order', [$counter->branch, $o->id]) }}">{{ $o->number }}</a></td><td>{{ $o->supplier }}</td><td>{{ ucfirst($o->status) }}</td><td>{{ $o->expected_on ?? '—' }}</td></tr>
        @empty
            <tr><td colspan="4">No purchase orders yet. Approve a requisition to create them.</td></tr>
        @endforelse
    </tbody></table>
@endsection
