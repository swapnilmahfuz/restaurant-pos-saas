@extends('layout')
@section('title', 'Leave')
@section('content')
    @include('payroll.nav')
    <ul>
        @forelse ($list as $l)
            <li>{{ $l->name }} · {{ substr($l->from_on, 0, 10) }} to {{ substr($l->to_on, 0, 10) }} · {{ $l->kind }} · {{ ucfirst($l->status) }}@if ($l->reason) · {{ $l->reason }}@endif
                @if ($counter->can('payroll.leave') && $l->status === 'requested')
                    <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'approved']) }}">@csrf<button type="submit">Approve</button></form>
                    <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'rejected']) }}">@csrf<button type="submit">Reject</button></form>
                @elseif ($counter->can('payroll.leave') && $l->status === 'approved')
                    <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'cancelled']) }}">@csrf<button type="submit">Cancel</button></form>
                @endif</li>
        @empty
            <li>No leave recorded.</li>
        @endforelse
    </ul>
    @if ($counter->can('payroll.leave'))
        <form method="POST" action="{{ route('staff.payroll.leaves.request', $counter->branch) }}">@csrf
            <label>Employee <select name="employee_id">@foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->name }}</option>@endforeach</select></label>
            <label>From <input type="date" name="from_on" required></label><label>To <input type="date" name="to_on" required></label>
            <label>Kind <select name="kind"><option value="paid">Paid</option><option value="unpaid">Unpaid</option></select></label>
            <label>Reason <input name="reason" maxlength="250"></label><button type="submit">Record leave</button>
        </form>
    @endif
@endsection
