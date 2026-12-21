@extends('layout')
@section('title', 'Holidays and leave')
@section('content')
    @include('payroll.nav')
    <div class="hr-bar"><div><h2 class="sr-only">Holidays &amp; leave</h2><p>Management records the request for the employee. There are no employee logins.</p></div></div>
    <div class="hr-split">
        <div class="hr-card"><h3>Record a request</h3>
            @if ($counter->can('payroll.leave'))
                <form method="POST" action="{{ route('staff.payroll.leaves.request', $counter->branch) }}" class="hr-form">@csrf
                    <label class="wide">Employee<input type="search" id="leave-q" placeholder="Search by name or ID" aria-label="Search employee"><select name="employee_id" data-pick="leave-q">@foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->name }} ({{ $e->code }})</option>@endforeach</select></label>
                    <label>Type<select name="type">@foreach ($names as $type => $label)<option value="{{ $type }}">{{ $label }}</option>@endforeach</select></label>
                    <label>Count as<select name="kind"><option value="">Use the allowance</option><option value="unpaid">Unpaid</option></select></label>
                    <label>From<input type="date" name="from_on" required></label><label>To<input type="date" name="to_on" required></label>
                    <label class="wide">Reason<input name="reason" maxlength="250"></label>
                    <p class="wide"><button type="submit">Record request</button></p>
                </form>
            @endif
            @if ($counter->can('payroll.leave'))<p class="hint">Days inside the owner's allowance are paid. Days beyond it become unpaid and the salary sheet deducts them.</p>@endif
        </div>
        <div class="hr-card"><h3>Allowances</h3>
            <p class="hint">Casual, sick, earned and special leave are per year. Weekly holidays are per month.</p>
            <table class="hr-table"><tbody>@foreach ($names as $type => $label)<tr><td>{{ $label }}</td><td class="r">{{ $quotas[$type] }} {{ $type === 'holiday' ? 'a month' : 'a year' }}</td></tr>@endforeach</tbody></table>
        </div>
    </div>
    @if ($counter->can('payroll.leave'))
        <div class="hr-card"><h3>Balances</h3>
            <div class="hr-tools"><input type="search" data-filter="bal-table" placeholder="Search by name or ID" aria-label="Search balances"></div>
            <table class="hr-table" id="bal-table"><thead><tr><th>Employee</th>@foreach ($names as $label)<th>{{ $label }}</th>@endforeach</tr></thead><tbody>
                @foreach ($employees as $e)<tr data-search="{{ mb_strtolower($e->name.' '.$e->code) }}"><td>{{ $e->name }}<br><small>{{ $e->code }}</small></td>@foreach ($names as $type => $label)<td>{{ $balances[$e->id][$type]['used'] }} / {{ $balances[$e->id][$type]['quota'] }}</td>@endforeach</tr>@endforeach
            </tbody></table><p class="hint">Used / allowed.</p>
        </div>
    @endif
    <div class="hr-card"><h3>Requests</h3>
        <div class="hr-tools"><input type="search" data-filter="leave-table" placeholder="Search by name or ID" aria-label="Search requests"></div>
        <table class="hr-table" id="leave-table"><thead><tr><th>Employee</th><th>Type</th><th>Dates</th><th>Count</th><th>Status</th><th class="r">Action</th></tr></thead><tbody>
            @forelse ($list as $l)
                <tr data-search="{{ mb_strtolower($l->name) }}"><td>{{ $l->name }}</td><td>{{ $names[$l->type] ?? ucfirst($l->type) }}</td><td>{{ substr($l->from_on, 0, 10) }} to {{ substr($l->to_on, 0, 10) }}</td><td><span class="hr-pill {{ $l->kind === 'unpaid' ? 'warn' : 'ok' }}">{{ $l->kind }}</span></td><td>{{ ucfirst($l->status) }}@if ($l->reason) · {{ $l->reason }}@endif</td>
                    <td><div class="hr-row-actions">
                        @if ($counter->can('payroll.leave') && $l->status === 'requested')
                            <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'approved']) }}">@csrf<button type="submit">Approve</button></form>
                            <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'rejected']) }}">@csrf<button type="submit" class="secondary">Reject</button></form>
                        @elseif ($counter->can('payroll.leave') && $l->status === 'approved')
                            <form method="POST" action="{{ route('staff.payroll.leaves.decide', [$counter->branch, $l->id, 'cancelled']) }}">@csrf<button type="submit" class="secondary">Cancel</button></form>
                        @endif
                    </div></td></tr>
            @empty
                <tr><td colspan="6">No leave recorded.</td></tr>
            @endforelse
        </tbody></table>
    </div>
@endsection
