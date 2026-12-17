@extends('layout')
@section('title', 'Complimentary items')
@section('content')
    @include('pos.navigation')
    @php($money = \App\Domain\Pos\Money::display(...))
    <div class="page-head"><h1>Complimentary items</h1></div>
    <p><small>Private reasons. Only the owner sees this page; reasons are never printed, exported or shown to staff.</small></p>
    <table>
        <thead><tr><th>When</th><th>Order</th><th>Item</th><th>Free</th><th>Value given away</th><th>By</th><th>Reason</th></tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ \Illuminate\Support\Carbon::parse($row->created_at)->timezone('Asia/Dhaka')->format('d M Y H:i') }}</td>
                <td>#{{ $row->order_ref }}@if ($row->status !== 'accepted') ({{ $row->status }})@endif</td>
                <td>{{ $row->product_name }}</td>
                <td>{{ $row->quantity }}</td>
                <td>{{ $money($row->quantity * $row->unit_price_minor) }}</td>
                <td>{{ $row->staff_name }}</td>
                <td>{{ $row->reason }}</td>
            </tr>
        @empty
            <tr><td colspan="7">No complimentary items yet.</td></tr>
        @endforelse
        </tbody>
    </table>
@endsection
