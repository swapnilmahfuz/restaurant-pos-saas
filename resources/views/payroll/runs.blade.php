@extends('layout')
@section('title', 'Payroll')
@section('content')
    @include('payroll.nav')
    <section><h2>Payroll policy</h2>
        @if (! $complete)<p><strong>The owner has not set the payroll policy yet. No payroll can be prepared until it is set.</strong></p>@endif
        @if ($counter->staff->role === 'owner')
            <form method="POST" action="{{ route('staff.payroll.policy', $counter->branch) }}">@csrf
                <label>Days in a month for one day's pay <input type="number" name="divisor_days" min="20" max="31" value="{{ $policy->divisor_days ?? '' }}" required></label>
                <label>Absent days reduce pay <select name="absence_deducts"><option value="1" @selected($policy && $policy->absence_deducts)>Yes</option><option value="0" @selected($policy && $policy->absence_deducts === 0)>No</option></select></label>
                <label>Unpaid leave reduces pay <select name="unpaid_leave_deducts"><option value="1" @selected($policy && $policy->unpaid_leave_deducts)>Yes</option><option value="0" @selected($policy && $policy->unpaid_leave_deducts === 0)>No</option></select></label>
                <label>Joining and leaving month <select name="proration"><option value="none" @selected($policy && $policy->proration === 'none')>Full salary</option><option value="calendar" @selected($policy && $policy->proration === 'calendar')>By calendar days worked</option></select></label>
                <button type="submit">Save policy</button>
            </form>
        @elseif ($policy)
            <p>{{ $policy->divisor_days }} days · absence {{ $policy->absence_deducts ? 'deducts' : 'does not deduct' }} · unpaid leave {{ $policy->unpaid_leave_deducts ? 'deducts' : 'does not deduct' }} · {{ $policy->proration === 'calendar' ? 'prorated by calendar days' : 'full salary in joining and leaving month' }}</p>
        @endif
    </section>
    <ul>@foreach ($runs as $r)<li><a href="{{ route('staff.payroll.run', [$counter->branch, $r->id]) }}">{{ $r->month }}</a> · {{ ucfirst($r->status) }}</li>@endforeach</ul>
    @if ($complete)
        <form method="POST" action="{{ route('staff.payroll.preview', $counter->branch) }}">@csrf
            <label>Month <input type="month" name="month" value="{{ now('Asia/Dhaka')->format('Y-m') }}" required></label><button type="submit">Prepare preview</button>
        </form>
    @endif
@endsection
