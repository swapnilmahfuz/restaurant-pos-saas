@extends('layout')
@section('title', 'Profit and loss · '.($all ? 'all branches' : $counter->branch->name))
@section('actions')
    @include('reports.filter')
@endsection
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <form method="GET" class="filters">
        <input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
        @if ($all)<input type="hidden" name="all" value="1">@endif
        <label>Group by
            <select name="by">@foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year'] as $code => $name)<option value="{{ $code }}" @selected($by === $code)>{{ $name }}</option>@endforeach</select>
        </label>
        <button type="submit">Group</button>
    </form>
    <p><strong>Operational profit = total sales (including VAT, SD and service charge, after refunds) − all recorded expenses − transfer losses.</strong> {{ $label }}, {{ $from }} to {{ $to }}. This is not statutory accounting.</p>
    <dl class="cards">
        <div><dt>Net sales</dt><dd>{{ $m($totals['net']) }}</dd></div>
        <div><dt>Expenses</dt><dd>{{ $m($totals['expenses']) }}</dd></div>
        <div><dt>Transfer loss</dt><dd>{{ $m($totals['transfer_loss']) }}</dd></div>
        <div><dt>Profit</dt><dd>{{ $totals['profit'] < 0 ? '-' : '' }}{{ $m(abs($totals['profit'])) }}</dd></div>
    </dl>
    @php($scale = max(1, ...array_map(fn ($row) => max($row['net_sales'], $row['expenses'], abs($row['profit'])), $rows ?: [['net_sales' => 1, 'expenses' => 0, 'profit' => 0]])))
    @php($count = max(1, count($rows)))
    @php($slot = min(60, intdiv(720, $count)))
    <svg viewBox="0 0 744 240" role="img" aria-label="Net sales, expenses and profit" class="chart">
        @foreach ($rows as $i => $row)
            @php($x = 12 + $i * $slot)
            @php($s = (int) round(180 * $row['net_sales'] / $scale))
            @php($e = (int) round(180 * $row['expenses'] / $scale))
            <g>
                <title>{{ $row['period'] }} · Net sales {{ $m($row['net_sales']) }} · Expenses {{ $m($row['expenses']) }} · Profit {{ $row['profit'] < 0 ? '-' : '' }}{{ $m(abs($row['profit'])) }}</title>
                <rect x="{{ $x }}" y="{{ 200 - $s }}" width="{{ max(2, intdiv($slot, 2) - 2) }}" height="{{ max($s, 1) }}" fill="#2f6f57"/>
                <rect x="{{ $x + intdiv($slot, 2) }}" y="{{ 200 - $e }}" width="{{ max(2, intdiv($slot, 2) - 2) }}" height="{{ max($e, 1) }}" fill="#b3261e"/>
            </g>
        @endforeach
    </svg>
    <p><small>Green: net sales. Red: expenses. Hover a pair for the figures.</small></p>
    <table>
        <thead><tr><th>{{ ucfirst($by) }}</th><th>Sales</th><th>Refunds</th><th>Net sales</th><th>Expenses</th><th>Transfer loss</th><th>Profit</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr><td>{{ $row['period'] }}</td><td>{{ $m($row['sales']) }}</td><td>{{ $m($row['refunds']) }}</td><td>{{ $m($row['net_sales']) }}</td><td>{{ $m($row['expenses']) }}</td><td>{{ $m($row['transfer_loss']) }}</td><td>{{ $row['profit'] < 0 ? '-' : '' }}{{ $m(abs($row['profit'])) }}</td></tr>
            @empty
                <tr><td colspan="7">Nothing recorded in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
