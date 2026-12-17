@extends('layout')
@section('title', 'Sales · '.($all ? 'all branches' : $counter->branch->name))
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <section class="toolbar">
        @include('reports.filter')
        @if ($counter->can('reports.export'))
            <div class="export-box">
                <a class="button" href="{{ route('staff.reports.download', ['branch' => $counter->branch, 'type' => 'summary', 'from' => $from, 'to' => $to] + ($all ? ['all' => 1] : [])) }}">Excel: these dates</a>
                <form method="GET" action="{{ route('staff.reports.download', ['branch' => $counter->branch, 'type' => 'summary']) }}" class="filters">
                    @if ($all)<input type="hidden" name="all" value="1">@endif
                    <label>Month <input type="month" name="month" value="{{ substr($to, 0, 7) }}" required></label>
                    <button type="submit">Excel: whole month</button>
                </form>
            </div>
        @endif
    </section>
    <p>Showing <strong>{{ $label }}</strong> ({{ $from }} to {{ $to }}, Asia/Dhaka). Sales count when a bill is paid; voids are excluded; refunds count on the day they are recorded.</p>
    <dl class="cards three">
        <div><dt>Settled gross sales</dt><dd>{{ $m($summary['gross']) }}</dd></div>
        <div><dt>Settled orders</dt><dd>{{ $summary['orders'] }}</dd></div>
        <div><dt>Average order value</dt><dd>{{ $m($summary['average']) }}</dd></div>
        <div><dt>Net sales (after refunds)</dt><dd>{{ $m($summary['net']) }}</dd></div>
        <div><dt>Refunds</dt><dd>{{ $m($summary['refunds']) }}</dd></div>
        <div><dt>Items sold</dt><dd>{{ $summary['items'] }}</dd></div>
    </dl>

    <section>
        <h2>Settled sales breakdown</h2>
        <table class="breakdown">
            <thead><tr><th>Sub total</th><th>VAT</th><th>SD</th><th>Service charge</th><th>Discount</th><th>Rounding</th></tr></thead>
            <tbody><tr><td>{{ $m($summary['subtotal']) }}</td><td>{{ $m($summary['vat']) }}</td><td>{{ $m($summary['sd']) }}</td><td>{{ $m($summary['service']) }}</td><td>{{ $m($summary['discount']) }}</td><td>{{ $m($summary['rounding']) }}</td></tr></tbody>
        </table>
        <p><small>Sub total is before discount and taxes. VAT, SD and service include amounts that were already inside the item prices.</small></p>
    </section>

    <section>
        <h2>Settled sales by order type</h2>
        <table>
            <thead><tr><th>Order type</th><th class="n">Orders</th><th class="n">Amount</th></tr></thead>
            <tbody>
                @foreach (\App\Domain\Pos\Billing::ORDER_TYPES as $code => $label)
                    <tr><td>{{ $label }}</td><td class="n">{{ $types[$code]['orders'] ?? 0 }}</td><td class="n">{{ $m($types[$code]['amount'] ?? 0) }}</td></tr>
                @endforeach
                @foreach (\App\Domain\Pos\Billing::DELIVERY_CHANNELS as $code => $label)
                    @if (isset($channels[$code]))
                        <tr><td>&nbsp;&nbsp;Delivery · {{ $label }}</td><td class="n">{{ $channels[$code]['orders'] }}</td><td class="n">{{ $m($channels[$code]['amount']) }}</td></tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </section>

    <div class="grid-2">
        <section>
            <h2>Top selling items</h2>
            @php($topMax = max(1, ...array_column($summary['top'], 'quantity') ?: [1]))
            <ol class="rank">
                @forelse ($summary['top'] as $item)
                    <li>
                        <span class="rank-no">{{ $loop->iteration }}</span>
                        <span class="rank-body">
                            <b>{{ $item['name'] }}@if ($item['deleted']) <small>(deleted item)</small>@endif</b>
                            <svg viewBox="0 0 100 4" preserveAspectRatio="none" class="rank-bar" aria-hidden="true"><rect width="100" height="4" rx="2" fill="#edf2ee"/><rect width="{{ round(100 * $item['quantity'] / $topMax, 1) }}" height="4" rx="2" fill="#995940"/></svg>
                        </span>
                        <span class="rank-val"><b>{{ $item['quantity'] }} sold{{ $item['comp'] > 0 ? ' · '.$item['comp'].' free' : '' }}</b><small>{{ $m($item['amount']) }}</small></span>
                    </li>
                @empty
                    <li>No sales in this period.</li>
                @endforelse
            </ol>
            <p><small>Item amounts are paid quantity × price before discounts and charges; complimentary units count in the quantity but add nothing to the amount.</small></p>
        </section>

        <section>
            <h2>Settled breakdown by payment method</h2>
            <table>
                <thead><tr><th>Method</th><th class="n">Orders</th><th class="n">Amount</th></tr></thead>
                <tbody>
                    @php($names = \App\Domain\Pos\Counter::METHODS)
                    @foreach (array_unique(array_merge($counter->methods(), array_keys($methods))) as $code)
                        <tr><td>{{ $names[$code] ?? ucfirst($code) }}</td><td class="n">{{ $methods[$code]['orders'] ?? 0 }}</td><td class="n">{{ $m($methods[$code]['amount'] ?? 0) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            @php($mixTotal = max(1, array_sum($mix)))
            @php($palette = ['#995940', '#b9775a', '#dcb59c', '#dca15c', '#6e3f2e', '#e6d8cc'])
            @if ($mix)
                <div class="donut-row">
                    <svg viewBox="0 0 42 42" class="donut" role="img" aria-label="Payment methods share">
                        <circle cx="21" cy="21" r="15.915" fill="none" stroke="#edf2ee" stroke-width="6"/>
                        @php($offset = 0)
                        @foreach ($mix as $method => $amount)
                            @php($share = 100 * $amount / $mixTotal)
                            <circle cx="21" cy="21" r="15.915" fill="none" stroke="{{ $palette[$loop->index % count($palette)] }}" stroke-width="6" stroke-dasharray="{{ round($share, 2) }} {{ round(100 - $share, 2) }}" stroke-dashoffset="{{ round(-$offset, 2) }}" transform="rotate(-90 21 21)"><title>{{ $method }} · {{ $m($amount) }}</title></circle>
                            @php($offset += $share)
                        @endforeach
                    </svg>
                    <ul class="legend">
                        @foreach ($mix as $method => $amount)
                            <li><i class="dot" data-c="{{ $loop->index % count($palette) }}"></i><span>{{ ucfirst($method) }}</span><b>{{ round(100 * $amount / $mixTotal) }}%</b><small>{{ $m($amount) }}</small></li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p>No payments in this period.</p>
            @endif
        </section>
    </div>

    @if (count($daily) > 1)
        @php($dayMax = max(1, ...array_map(fn ($d) => $d['gross'], $daily)))
        @php($n = count($daily))
        <h2>Sales trend</h2>
        <svg viewBox="0 0 744 230" role="img" aria-label="Daily gross sales" class="chart">
            @foreach ($daily as $date => $day)
                @php($height = (int) round(170 * $day['gross'] / $dayMax))
                @php($w = max(4, min(40, (int) floor(720 / $n) - 4)))
                @php($x = 12 + $loop->index * (720 / $n))
                <g>
                    <title>{{ $date }} · {{ $m($day['gross']) }}</title>
                    <rect x="{{ round($x, 1) }}" y="{{ 190 - $height }}" width="{{ $w }}" height="{{ max($height, 1) }}" rx="3" fill="{{ $day['gross'] > 0 ? '#995940' : '#c7d3cc' }}"/>
                    @if ($n <= 31 || $loop->index % ceil($n / 31) === 0)<text x="{{ round($x + $w / 2, 1) }}" y="210" font-size="9" text-anchor="middle">{{ substr($date, 8, 2) }}</text>@endif
                </g>
            @endforeach
        </svg>
        <p><small>Each bar is one business day. Hover a bar for the date and amount.</small></p>
    @endif

    @php($max = max(1, ...$summary['hours']))
    <h2>Sales by hour</h2>
    <svg viewBox="0 0 744 230" role="img" aria-label="Sales by hour of day" class="chart">
        @foreach ($summary['hours'] as $hour => $amount)
            @php($height = (int) round(180 * $amount / $max))
            <g>
                <title>{{ sprintf('%02d:00–%02d:59', $hour, $hour) }} · {{ $m($amount) }}</title>
                <rect x="{{ 12 + $hour * 30 }}" y="{{ 190 - $height }}" width="24" height="{{ max($height, 1) }}" rx="3" fill="{{ $amount > 0 ? '#995940' : '#c7d3cc' }}"/>
                <text x="{{ 24 + $hour * 30 }}" y="210" font-size="10" text-anchor="middle">{{ $hour }}</text>
            </g>
        @endforeach
    </svg>
    <p><small>Hours use the Asia/Dhaka clock; multi-day ranges add the same hour of every day.</small></p>
@endsection
