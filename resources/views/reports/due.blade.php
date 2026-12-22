@extends('layout')
@section('title', 'Daily due list · '.$date)
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <script src="{{ asset('due.js') }}?v={{ @filemtime(public_path('due.js')) }}" defer></script>
@endpush
@section('content')
    @include('reports.nav')
    @php($t = fn (int $minor) => \App\Domain\Reports\CashCheck::taka($minor))
    @php($restaurant = $counter->staff->restaurant->name ?? $counter->branch->name)
    @php($sheet = ['restaurant' => $restaurant, 'branch' => $counter->branch->name, 'date' => $date, 'total' => $t($total), 'rows' => array_map(fn ($r) => ['date' => $r['date'], 'name' => $r['name'], 'type' => $r['type'], 'due' => $t($r['due'])], $rows)])
    <h2 class="sr-only">Daily due list</h2>
    <p class="cash-status">Every expense that is still unpaid up to the chosen date (the total due on that day). The picture can be downloaded once the daily report of that day has been saved in Cash checking.</p>
    <form method="GET" class="filters"><label>Up to date <input type="date" name="date" value="{{ $date }}" max="{{ \App\Domain\Reports\Period::today($counter->branch->business_day_cutoff ?? '00:00') }}"></label><button type="submit">Open</button></form>
    @if (! $saved)<p class="cash-status" role="status">The daily report of this day is not saved yet, so the picture download is off. <a href="{{ route('staff.reports.cash', [$counter->branch, 'date' => $date]) }}">Open Cash checking</a></p>@endif
    <div class="report-tools"><button type="button" id="due-png" @disabled(! $saved)>Download image (PNG)</button></div>
    <article class="report-sheet" id="due-sheet" data-sheet="{{ json_encode($sheet, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}">
        <h2 class="r-brand">{{ $restaurant }}</h2>
        <p class="r-title">Daily due list</p>
        <p class="r-date">Total due till {{ \Illuminate\Support\Carbon::parse($date)->format('d F Y') }} · {{ $counter->branch->name }}</p>
        <table><thead><tr><th>Date</th><th>Expense</th><th>Type</th><th>Due</th></tr></thead><tbody>
            @forelse ($rows as $r)<tr><td>{{ $r['date'] }}</td><td>{{ $r['name'] }}</td><td>{{ $r['type'] }}</td><td>{{ $t($r['due']) }}</td></tr>@empty<tr><td colspan="4">No unpaid expenses.</td></tr>@endforelse
        </tbody></table>
        <p class="r-total">Total due: {{ $t($total) }}</p>
    </article>
@endsection
