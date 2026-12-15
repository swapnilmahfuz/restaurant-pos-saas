@extends('layout')
@section('title', $open ? 'Open visits' : 'Bill history')
@section('content')
    @include('pos.navigation')
    <div class="table-wrap">
    <table>
        <thead><tr><th>Bill</th><th>Visit</th><th>Status</th><th>Date and time</th></tr></thead>
        <tbody>
        @forelse ($bills as $bill)
            <tr>
                <td><a href="{{ route('staff.pos.bill', [$counter->branch, $bill->id]) }}"><strong>Bill #{{ $bill->id }}</strong></a></td>
                <td>{{ $bill->visit_label ?: '—' }}</td>
                <td><span class="pill {{ $bill->status === 'settled' ? 'ok' : ($bill->status === 'open' ? 'warn' : 'off') }}">{{ ucfirst($bill->status) }}</span></td>
                <td>{{ $bill->created_at }}</td>
            </tr>
        @empty
            <tr><td colspan="4">{{ $open ? 'No open visits.' : 'No bills for this branch.' }}</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('pos.pages', ['pages' => $bills])
@endsection
