@extends('layout')
@section('title', 'Sales · '.($all ? 'all branches' : $counter->branch->name))
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @include('reports.filter')
    <p>Showing <strong>{{ $label }}</strong> ({{ $from }} to {{ $to }}, Asia/Dhaka). Sales count when a bill is paid; voids are excluded; refunds count on the day they are recorded.</p>
    <dl class="cards">
        <div><dt>Gross total sales</dt><dd>{{ $m($summary['gross']) }}</dd></div>
        <div><dt>Refunds</dt><dd>{{ $m($summary['refunds']) }}</dd></div>
        <div><dt>Net sales</dt><dd>{{ $m($summary['net']) }}</dd></div>
        <div><dt>Discount</dt><dd>{{ $m($summary['discount']) }}</dd></div>
        <div><dt>Orders</dt><dd>{{ $summary['orders'] }}</dd></div>
        <div><dt>Average order value</dt><dd>{{ $m($summary['average']) }}</dd></div>
        <div><dt>Items sold</dt><dd>{{ $summary['items'] }}</dd></div>
    </dl>
    @php($max = max(1, ...$summary['hours']))
    <h2>Sales by hour</h2>
    <svg viewBox="0 0 744 230" role="img" aria-label="Sales by hour of day" class="chart">
        @foreach ($summary['hours'] as $hour => $amount)
            @php($height = (int) round(180 * $amount / $max))
            <g>
                <title>{{ sprintf('%02d:00–%02d:59', $hour, $hour) }} · {{ $m($amount) }}</title>
                <rect x="{{ 12 + $hour * 30 }}" y="{{ 190 - $height }}" width="24" height="{{ max($height, 1) }}" fill="{{ $amount > 0 ? '#2f6f57' : '#c7d3cc' }}"/>
                <text x="{{ 24 + $hour * 30 }}" y="210" font-size="10" text-anchor="middle">{{ $hour }}</text>
            </g>
        @endforeach
    </svg>
    <p><small>Hover a bar for the hour and amount. Hours use the Asia/Dhaka clock; multi-day ranges add the same hour of every day.</small></p>
    <h2>Top items</h2>
    <table>
        <thead><tr><th>Item</th><th>Quantity</th><th>Sales amount</th></tr></thead>
        <tbody>
            @forelse ($summary['top'] as $item)
                <tr><td>{{ $item['name'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ $m($item['amount']) }}</td></tr>
            @empty
                <tr><td colspan="3">No sales in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p><small>Item amounts are quantity × price before discounts and charges.</small></p>
@endsection
