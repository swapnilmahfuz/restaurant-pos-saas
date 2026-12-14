@extends('layout')
@section('title', 'Cash closing · '.$date)
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <form method="GET" class="filters"><label>Business day <input type="date" name="date" value="{{ $date }}"></label><button type="submit">Open</button></form>
    @php($closed = $closing && $closing->status === 'closed')
    <p>{{ $closed ? 'Closed' : ($closing ? 'Draft (saved automatically while you type)' : 'Not started') }}.
        Cash taken {{ $m($cash['in']) }}, cash refunded {{ $m($cash['refunded']) }}, cash paid out for expenses {{ $m($cash['paid_out']) }}.
        @if ($open > 0) <strong>{{ $open }} bill(s) are still open.</strong> @endif</p>
    <form id="cash-form" method="POST" action="{{ route('staff.reports.cash.save', $counter->branch) }}" data-autosave="{{ $closed ? '' : '1' }}">
        @csrf
        <input type="hidden" name="date" value="{{ $date }}">
        <fieldset @disabled($closed)>
            <label>Opening float <input name="opening_float" inputmode="decimal" value="{{ $m((int) ($closing->opening_float_minor ?? 0)) }}" maxlength="12"></label>
            <h2>Count the drawer</h2>
            @foreach ($denominations as $value)
                <label>{{ $value }} × <input type="number" name="denominations[{{ $value }}]" min="0" max="100000" value="{{ $counts[(string) $value] ?? 0 }}"></label>
            @endforeach
            <p>Counted total: <output id="cash-total">{{ $m((int) ($closing->counted_minor ?? 0)) }}</output> (the server recalculates it)</p>
            <h2>Checklist</h2>
            @foreach ($checklist as $key => $label)
                <label class="option"><input type="checkbox" name="checklist[]" value="{{ $key }}" @checked($ticked[$key] ?? false)> {{ $label }}</label>
            @endforeach
            <label>Handing over to (optional) <input name="handover_to" maxlength="80" value="{{ $closing->handover_to ?? '' }}"></label>
            <label>Shift handover notes <input name="notes" maxlength="500" value="{{ $closing->notes ?? '' }}"></label>
            <p id="autosave-status" role="status"></p>
            <button type="submit">Save draft</button>
        </fieldset>
    </form>
    @if ($closed)
        <p>Expected {{ $m((int) $closing->expected_minor) }} · Counted {{ $m((int) $closing->counted_minor) }} · Variance {{ $closing->variance_minor < 0 ? '-' : '' }}{{ $m(abs((int) $closing->variance_minor)) }}</p>
        @if ($counter->staff->role === 'owner')
            <form method="POST" action="{{ route('staff.reports.cash.reopen', $counter->branch) }}">
                @csrf
                <input type="hidden" name="date" value="{{ $date }}">
                <label>Reason to reopen <input name="reason" maxlength="250" required></label>
                <button type="submit">Reopen day (owner)</button>
            </form>
        @else
            <p>Only the owner can reopen a closed day.</p>
        @endif
    @elseif ($closing)
        <form method="POST" action="{{ route('staff.reports.cash.close', $counter->branch) }}">
            @csrf
            <input type="hidden" name="date" value="{{ $date }}">
            <p>Closing fixes the expected cash ({{ $m((int) $closing->opening_float_minor + $cash['in'] - $cash['refunded'] - $cash['paid_out']) }} now) and the variance. Save your latest changes first.</p>
            <button type="submit">Close the day</button>
        </form>
    @endif
    <script src="{{ asset('cash.js') }}?v={{ @filemtime(public_path('cash.js')) }}" defer></script>
@endsection
