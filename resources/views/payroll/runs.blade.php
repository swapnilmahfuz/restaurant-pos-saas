@extends('layout')
@section('title', 'Salary sheet')
@section('content')
    @include('payroll.nav')
    <div class="hr-bar"><div><h2 class="sr-only">Salary sheet</h2><p>Everyone is paid the full gross by default. Only absences and unpaid leave are deducted.</p></div>
        @if ($counter->staff->role === 'owner')<a class="hr-btn g" href="{{ route('staff.payroll.settings', [$counter->branch, 'salary']) }}">Salary rules</a>@endif</div>
    @if (! $complete)
        <p class="hr-note warn"><strong>The owner has not set the payroll policy yet. No payroll can be prepared until it is set.</strong>@if ($counter->staff->role === 'owner') <a href="{{ route('staff.payroll.settings', [$counter->branch, 'salary']) }}">Set it now.</a>@endif</p>
    @elseif ($policy)
        <p class="hr-note">One day's pay = gross ÷ {{ $policy->divisor_days }} · absence {{ $policy->absence_deducts ? 'deducts' : 'does not deduct' }} · unpaid leave {{ $policy->unpaid_leave_deducts ? 'deducts' : 'does not deduct' }} · holiday encashment {{ $policy->encash_holidays ? 'on' : 'off' }} · {{ $policy->proration === 'calendar' ? 'prorated by calendar days' : 'full salary in joining and leaving month' }}</p>
    @endif
    @if ($complete)
        <form method="POST" action="{{ route('staff.payroll.preview', $counter->branch) }}" class="hr-card hr-tools">@csrf
            <label>Month <input type="month" name="month" value="{{ now('Asia/Dhaka')->format('Y-m') }}" required></label><button type="submit">Prepare sheet</button>
        </form>
    @endif
    <div class="hr-card"><h3>Months</h3>
        <table class="hr-table"><thead><tr><th>Month</th><th>Status</th><th></th></tr></thead><tbody>
            @forelse ($runs as $r)<tr><td>{{ $r->month }}</td><td><span class="hr-pill {{ $r->status === 'finalized' ? 'ok' : 'warn' }}">{{ $r->status === 'preview' ? 'Draft' : ucfirst($r->status) }}</span></td><td class="r"><a class="hr-btn s o" href="{{ route('staff.payroll.run', [$counter->branch, $r->id]) }}">Open</a></td></tr>@empty<tr><td colspan="3">No month prepared yet.</td></tr>@endforelse
        </tbody></table>
    </div>
@endsection
