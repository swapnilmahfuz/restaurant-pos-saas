@extends('layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/items-sold.css') }}?v={{ @filemtime(public_path('css/items-sold.css')) }}">
@endpush
@section('title', 'Order History')
@section('content')
    @include('pos.navigation')
    @php($money = \App\Domain\Pos\Money::display(...))
    @php($carry = ['range' => $range, 'from' => $range === 'custom' ? $from : null, 'to' => $range === 'custom' ? $to : null, 'category' => $category ?: null, 'q' => $q ?: null])
    <form method="GET" action="{{ route('staff.pos.items', $counter->branch) }}" class="is-bar">
        <label>Period
            <select name="range" aria-label="Period">
                @foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'last_week' => 'Last week', 'month' => 'This month', 'custom' => 'Custom range'] as $code => $name)
                    <option value="{{ $code }}" @selected($range === $code)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label>From <input type="date" name="from" value="{{ $from }}"></label>
        <label>To <input type="date" name="to" value="{{ $to }}"></label>
        <label>Category
            <select name="category"><option value="">All categories</option>@foreach ($report['categories'] as $name)<option @selected($category === $name)>{{ $name }}</option>@endforeach<option value="__none" @selected($category === '__none')>No category</option></select>
        </label>
        <label>Find item <input type="search" name="q" value="{{ $q }}" maxlength="60" placeholder="e.g. burger"></label>
        <button type="submit">Show</button>
    </form>
    <p class="is-note">Showing {{ $label }} (Asia/Dhaka). The From and To dates are used when the period is "Custom range". Sales count when a bill is paid; voids are left out; refunds are counted on the day they are recorded. Modifiers such as extra cheese are counted inside their item. The longest range is 3 months.</p>
    <div class="is-kpis">
        <div><b>{{ $report['pieces'] }}</b><span>Items sold (pieces)</span></div>
        <div><b>{{ $money($report['amount']) }}</b><span>Item sales</span></div>
        <div><b>{{ count($report['items']) }}</b><span>Different items</span></div>
    </div>
    <section class="is-panel">
        <table class="is-table">
            <thead><tr>
                @foreach (['name' => ['Item', ''], 'category' => ['Category', 'hide-s'], 'quantity' => ['Pieces', 'num'], 'comp' => ['Complimentary', 'num hide-s'], 'amount' => ['Amount', 'num']] as $column => [$name, $class])
                    <th class="{{ $class }}"><a href="{{ route('staff.pos.items', [$counter->branch] + $carry + ['sort' => $column, 'dir' => $sort === $column && $descending ? 'asc' : 'desc']) }}">{{ $name }}@if ($sort === $column) {{ $descending ? '▾' : '▴' }}@endif</a></th>
                @endforeach
            </tr></thead>
            <tbody>
                @php($max = max(1, ...array_column($report['items'], 'quantity') ?: [1]))
                @forelse ($report['items'] as $item)
                    @php($isOpen = $open !== null && mb_strtolower($open) === mb_strtolower($item['name']))
                    <tr @class(['is-item', 'is-open' => $isOpen])>
                        <td><a href="{{ $isOpen ? route('staff.pos.items', [$counter->branch] + $carry + ['sort' => $sort, 'dir' => $descending ? 'desc' : 'asc']) : route('staff.pos.items', [$counter->branch] + $carry + ['sort' => $sort, 'dir' => $descending ? 'desc' : 'asc', 'item' => $item['name']]) }}" class="is-name"><b>{{ $item['name'] }}</b>@if ($item['deleted'])<small> (deleted item)</small>@endif<span class="is-meter"><i class="is-w{{ (int) round($item['quantity'] / $max * 20) * 5 }}"></i></span></a></td>
                        <td class="hide-s">{{ $item['category'] ?? '—' }}</td>
                        <td class="num"><b>{{ $item['quantity'] }}</b></td>
                        <td class="num hide-s">{{ $item['comp'] ?: '–' }}</td>
                        <td class="num">{{ $money($item['amount']) }}</td>
                    </tr>
                    @if ($isOpen)
                        <tr class="is-sub"><td colspan="5">
                            <table>
                                <thead><tr><th>Order</th><th>Paid</th><th class="hide-s">Token</th><th class="num">Pieces</th><th class="num">Amount</th></tr></thead>
                                <tbody>
                                    @foreach ($orders as $order)
                                        <tr>
                                            <td><a href="{{ route('staff.pos.bill', [$counter->branch, $order->bill_id]) }}">#{{ $order->order_ref }}</a></td>
                                            <td>{{ \Illuminate\Support\Carbon::parse($order->settled_at, 'UTC')->timezone('Asia/Dhaka')->format('d/m/Y, H:i') }}</td>
                                            <td class="hide-s">{{ $order->collection_token ?: '—' }}</td>
                                            <td class="num">{{ $order->quantity }}</td>
                                            <td class="num">{{ $money((int) $order->amount) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <p class="is-note">The latest {{ $orders->count() }} orders with this item (at most 100). Tap an order number to open its bill.</p>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5">No sales in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
@endsection
