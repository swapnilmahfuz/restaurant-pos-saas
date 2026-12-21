@extends('layout')
@section('title', 'Payroll '.$run->month)
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <div class="hr-bar"><div><h2 class="sr-only">Salary sheet · {{ $run->month }}</h2><p>{{ $run->status === 'preview' ? 'Draft' : ucfirst($run->status) }}</p></div>
        <div class="hr-actions"><a class="hr-btn g" href="{{ route('staff.payroll.runs', $counter->branch) }}">← Months</a>@if ($counter->can('payroll.export'))<a class="hr-btn o" href="{{ route('staff.payroll.payslips', [$counter->branch, $run->id]) }}">All payslips (PDF)</a>@endif</div></div>
    <div class="hr-tools"><input type="search" data-filter="run-table" placeholder="Search by name or ID" aria-label="Search the salary sheet"></div>
    <table class="hr-table" id="run-table"><thead><tr><th>Employee</th><th>Branch</th><th>Gross</th><th>Deduction</th><th>Holiday encashment</th><th>Advance recovery</th><th>Corrections</th><th>Net</th><th>Paid</th><th>Notes</th></tr></thead><tbody>
        @foreach ($lines as $l)
            @php($d = json_decode($l->details, true))
            <tr data-search="{{ mb_strtolower($l->name.' '.$l->code) }}"><td>{{ $l->name }}<br><small>{{ $l->code }}</small></td><td>{{ $l->branch }}</td><td>{{ $m((int) $l->gross_minor) }}</td><td>{{ $m((int) $l->deduction_minor) }}</td><td>{{ $m((int) $l->encashment_minor) }}</td><td>{{ $m((int) $l->recovery_minor) }}</td><td>{{ $m((int) $l->adjustment_minor) }}</td><td><strong>{{ $m((int) $l->net_minor) }}</strong></td><td>{{ $m((int) $l->paid_minor) }}</td>
                <td>@if ($d['absent']) Absent: {{ implode(', ', $d['absent']) }}. @endif @if ($d['unpaid_leave']) Unpaid leave: {{ count($d['unpaid_leave']) }} day(s). @endif @if ($d['rostered_without_attendance']) {{ $d['rostered_without_attendance'] }} rostered day(s) have no attendance (counted as present). @endif
                    @if ($counter->can('payroll.export'))<a href="{{ route('staff.payroll.payslip', [$counter->branch, $run->id, $l->id]) }}">Payslip (PDF){{ $run->status === 'finalized' ? '' : ' · draft' }}</a>@endif
                    @if ($run->status === 'finalized')
                        @if ($l->net_minor > $l->paid_minor && $counter->can('payroll.pay'))
                            <form method="POST" action="{{ route('staff.payroll.pay', [$counter->branch, $run->id, $l->id]) }}">@csrf
                                <select name="method" aria-label="Method">@foreach ($counter->methods() as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach</select><input name="reference" placeholder="Reference" maxlength="120"><button type="submit">Pay {{ $m((int) $l->net_minor - (int) $l->paid_minor) }}</button>
                            </form>
                        @endif
                        @if ($counter->staff->role === 'owner')
                            <form method="POST" action="{{ route('staff.payroll.adjust', [$counter->branch, $run->id, $l->id]) }}">@csrf
                                <input name="amount" placeholder="Correction (+ or -)" inputmode="decimal" required><input name="reason" placeholder="Reason" maxlength="250" required><button type="submit">Correct</button>
                            </form>
                        @endif
                    @endif</td></tr>
        @endforeach
    </tbody></table>
    @if ($run->status === 'preview')
        <form method="POST" action="{{ route('staff.payroll.preview', $counter->branch) }}">@csrf<input type="hidden" name="month" value="{{ $run->month }}"><button type="submit">Recalculate preview</button></form>
        @if ($counter->staff->role === 'owner')<form method="POST" action="{{ route('staff.payroll.run.step', [$counter->branch, $run->id, 'approve']) }}">@csrf<button type="submit">Approve payroll</button></form>@else<p>Waiting for the owner to approve.</p>@endif
    @elseif ($run->status === 'approved')
        <form method="POST" action="{{ route('staff.payroll.run.step', [$counter->branch, $run->id, 'finalize']) }}">@csrf<button type="submit">Finalise and record the expense</button></form>
    @endif
    @if ($counter->can('payroll.export'))<p><a href="{{ route('staff.payroll.export', [$counter->branch, 'payroll', 'month' => $run->month]) }}">Payroll (.xlsx)</a> · <a href="{{ route('staff.payroll.export', [$counter->branch, 'advances']) }}">Advances (.xlsx)</a></p>@endif
@endsection
