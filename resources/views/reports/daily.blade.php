@extends('layout')
@section('title', 'Daily reports · '.$date)
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
@endpush
@section('content')
    @include('reports.nav')
    @php($t = fn (int $minor) => \App\Domain\Reports\CashCheck::taka($minor))
    @php($saved = collect($reports)->every(fn ($r) => $r['saved']))
    @php($label = ['matched' => 'Balanced', 'tolerance' => 'Within tolerance', 'mismatch' => 'Mismatch', 'unknown' => 'Not counted yet'])
    @php($restaurant = $counter->staff->restaurant->name ?? $counter->branch->name)
    @php($sheet = ['restaurant' => $restaurant, 'branch' => $counter->branch->name, 'date' => $date, 'shifts' => $shifts, 'reports' => array_map(fn ($r) => [
        'name' => $r['name'], 'starting' => $t($r['manual']['starting']), 'sales' => $t($r['sales']), 'paid' => $t($r['paid']), 'bank' => $t($r['manual']['bank']), 'bkash' => $t($r['manual']['bkash']),
        'other' => $t($r['manual']['other']), 'savings' => $t($r['manual']['savings']), 'expected' => $t($r['expected']), 'actual' => $r['counted'] ? $t($r['actual']) : 'Not counted yet',
        'difference' => $r['difference'] === null ? 'Not counted yet' : $t($r['difference']), 'band' => $r['band'], 'previous' => $t($r['previous'] ?? 0), 'advance' => $r['advance'] ? $t($r['advance']) : null,
        'expenses' => array_map(fn ($e) => ['name' => $e['name'], 'type' => $e['type'], 'amount' => $t($e['amount'])], $r['expenses']),
    ], $reports)])
    <form method="GET" class="filters"><label>Business date <input type="date" name="date" value="{{ $date }}"></label><button type="submit">Open</button></form>
    @if (! $saved)<p class="cash-status" role="status">Some of this day has not been saved in Cash checking yet, so figures are live and the picture download is off. <a href="{{ route('staff.reports.cash', [$counter->branch, 'date' => $date]) }}">Open Cash checking</a></p>@endif
    <div class="report-tools">
        <button type="button" id="png-btn" @disabled(! $saved)>Download image (PNG)</button>
        <button type="button" id="print-btn">Print / Save as PDF</button>
        <a class="button" href="{{ route('staff.reports.daily.csv', [$counter->branch, 'date' => $date]) }}">Export CSV</a>
    </div>
    <article class="report-sheet" id="report-sheet" data-sheet="{{ json_encode($sheet, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}">
        <h2 class="r-brand">{{ $restaurant }}</h2>
        <p class="r-title">Daily Cash Checking Report</p>
        <p class="r-date">{{ \Illuminate\Support\Carbon::parse($date)->format('d F Y') }} · {{ $counter->branch->name }}</p>
        @foreach ($reports as $r)
            @if ($shifts)<hr><h3>{{ $r['name'] }} shift</h3>@endif
            <h3>Cash Summary</h3>
            <p class="r">Starting cash: {{ $t($r['manual']['starting']) }}</p>
            <p class="r">Net sales: {{ $t($r['sales']) }}</p>
            @if ($r['advance'])<p class="r">Reservation advances (cash): {{ $t($r['advance']) }}</p>@endif
            <p class="r">Expenses paid: {{ $t($r['paid']) }}</p>
            <p class="r">Bank POS: {{ $t($r['manual']['bank']) }}</p>
            <p class="r">bKash: {{ $t($r['manual']['bkash']) }}</p>
            <p class="r">Other Payments: {{ $t($r['manual']['other']) }}</p>
            <p class="r">Savings / Owner Transfer: {{ $t($r['manual']['savings']) }}</p>
            <p class="r">Expected cash: {{ $t($r['expected']) }}</p>
            <p class="r">Actual cash: {{ $r['counted'] ? $t($r['actual']) : 'Not counted yet' }}</p>
            <p class="r-diff {{ $r['band'] }}">Difference: {{ $r['difference'] === null ? 'Not counted yet' : $t($r['difference']).' · '.$label[$r['band']] }}</p>
            <h3>Expenses Paid {{ $shifts ? 'in this shift' : 'Today' }}</h3>
            <table><thead><tr><th>Expense</th><th>Type</th><th>Amount</th></tr></thead><tbody>
                @forelse ($r['expenses'] as $e)<tr><td>{{ $e['name'] }}</td><td>{{ $e['type'] }}</td><td>{{ $t($e['amount']) }}</td></tr>@empty<tr><td colspan="3">No cash expenses were paid.</td></tr>@endforelse
            </tbody></table>
            <p class="r-total">Total paid: {{ $t($r['paid']) }}</p>
            <h3>Cash Update</h3>
            <p class="r">{{ $shifts && ($r['order'] ?? 0) > 1 ? 'Previous shift closing' : 'Previous closing' }}: {{ $t($r['previous'] ?? 0) }}</p>
            <p class="r">{{ $shifts ? 'Closing cash of this shift' : "Today's actual cash" }}: {{ $r['counted'] ? $t($r['actual']) : 'Not counted yet' }}</p>
            @if ($r['explanation'])<p class="r">Note: {{ $r['explanation'] }}</p>@endif
        @endforeach
        <p class="r-small">Generated from the server records. Amounts in BDT.</p>
    </article>
    <script src="{{ asset('daily.js') }}?v={{ @filemtime(public_path('daily.js')) }}" defer></script>
@endsection
