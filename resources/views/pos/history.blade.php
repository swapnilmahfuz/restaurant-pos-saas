@extends('layout')
@section('title', $open ? 'Open visits' : 'Bill history')
@section('content')
    @include('pos.navigation')
    <form method="GET" action="{{ route('staff.pos.history', $counter->branch) }}" class="filters history-search">
        @if ($open)<input type="hidden" name="status" value="open">@endif
        <label>Bill, order number or token <input name="q" value="{{ $term }}" maxlength="40" autocomplete="off" placeholder="e.g. 12 or the token"></label>
        <label>Date <input type="date" name="date" value="{{ $date }}"></label>
        <button type="submit">Search</button>
        @if ($term !== '' || $date)<a class="button" href="{{ route('staff.pos.history', array_filter(['branch' => $counter->branch, 'status' => $open ? 'open' : null])) }}">Clear</a>@endif
    </form>
    <p><small>Order numbers and tokens repeat every day, so add the date to find one order. A bill number alone is enough.</small></p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Bill</th><th>Orders and tokens</th><th>Visit</th><th>Status</th><th>Date and time</th></tr></thead>
        <tbody>
        @forelse ($bills as $bill)
            <tr>
                <td><a href="{{ route('staff.pos.bill', [$counter->branch, $bill->id]) }}"><strong>Bill #{{ $bill->id }}</strong></a></td>
                <td>
                    @forelse ($details->get($bill->id, []) as $order)
                        <div>#{{ $order->day_number }}@if ($order->collection_token) · Token {{ $order->collection_token }}@endif <small>{{ $order->business_date }}@if ($order->status !== 'accepted') · {{ $order->status }}@endif</small></div>
                    @empty
                        —
                    @endforelse
                </td>
                <td>{{ $bill->visit_label ?: '—' }}</td>
                <td><span class="pill {{ $bill->status === 'settled' ? 'ok' : ($bill->status === 'open' ? 'warn' : 'off') }}">{{ ucfirst($bill->status) }}</span></td>
                <td>{{ $bill->created_at }}</td>
            </tr>
        @empty
            <tr><td colspan="5">{{ $open ? 'No open visits.' : 'No bills for this branch.' }}</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('pos.pages', ['pages' => $bills])
@endsection
