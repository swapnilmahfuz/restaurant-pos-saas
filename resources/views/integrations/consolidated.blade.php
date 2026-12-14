@extends('layout')
@section('title', 'All branches')
@section('content')
    @include('integrations.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <form method="GET" action="{{ route('staff.integrations.consolidated', $counter->branch) }}">
        <label>From <input type="date" name="from" value="{{ $from }}"></label><label>To <input type="date" name="to" value="{{ $to }}"></label><button type="submit">Show</button>
    </form>
    <table><thead><tr><th>Branch</th><th>Bills</th><th>Sales</th><th>Refunds</th><th>Expenses</th><th>Sales less refunds and expenses</th></tr></thead><tbody>
        @foreach ($rows as $r)<tr><td>{{ $r['name'] }}</td><td>{{ $r['bills'] }}</td><td>{{ $m($r['gross']) }}</td><td>{{ $m($r['refunds']) }}</td><td>{{ $m($r['expenses']) }}</td><td>{{ $r['margin'] < 0 ? '-' : '' }}{{ $m(abs($r['margin'])) }}</td></tr>@endforeach
        <tr><th>Total</th><th>{{ array_sum(array_column($rows, 'bills')) }}</th><th>{{ $m(array_sum(array_column($rows, 'gross'))) }}</th><th>{{ $m(array_sum(array_column($rows, 'refunds'))) }}</th><th>{{ $m(array_sum(array_column($rows, 'expenses'))) }}</th>@php($t = array_sum(array_column($rows, 'margin')))<th>{{ $t < 0 ? '-' : '' }}{{ $m(abs($t)) }}</th></tr>
    </tbody></table>
    <p>Branches where you do not hold POS and Reports are not listed. Sandbox accounts show sandbox figures only. This is a simple view, not a statutory ledger.</p>
@endsection
