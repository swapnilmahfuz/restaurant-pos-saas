@extends('layout')
@section('title', 'Mark attendance')
@section('content')
    @include('payroll.nav')
    @php($t12 = fn (string $t) => \Illuminate\Support\Carbon::createFromFormat('H:i', $t)->format('g:i A'))
    @php($present = $rows->filter(fn ($r) => $r->mark && $r->mark->status !== 'absent'))
    <div class="hr-bar">
        <div><h2 class="sr-only">Mark attendance</h2><p>Mark each person as they arrive. Default start time <b>{{ $t12($rules['start']) }}</b>. Without a time, "Present" means on time.</p></div>
        <form method="GET" class="hr-tools"><label>Date <input type="date" name="date" value="{{ $date }}" max="{{ now('Asia/Dhaka')->toDateString() }}" data-autosubmit-input></label><noscript><button type="submit">Show</button></noscript></form>
    </div>
    <div class="hr-kpis">
        <div class="hr-kpi"><small>Present</small><b>{{ $present->count() }}</b></div>
        <div class="hr-kpi"><small>Late</small><b>{{ $rows->where('late', '>', 0)->count() }}</b></div>
        <div class="hr-kpi"><small>Absent</small><b>{{ $rows->filter(fn ($r) => $r->mark && $r->mark->status === 'absent')->count() }}</b></div>
        <div class="hr-kpi"><small>Not marked yet</small><b>{{ $rows->filter(fn ($r) => ! $r->mark)->count() }}</b></div>
    </div>
    @if ($future)<p class="hr-note warn">You cannot record attendance for a future day.</p>@endif
    <div class="hr-card">
        <div class="hr-tools"><input type="search" data-filter="att-table" placeholder="Search by name or ID" aria-label="Search employees"></div>
        <table class="hr-table" id="att-table"><thead><tr><th>Employee</th><th>Start</th><th>Entry time (pick how late, or set the time)</th><th>Status</th><th class="r">Mark</th></tr></thead><tbody>
            @forelse ($rows as $r)
                @php($e = $r->employee)
                @php($shown = $r->mark && $r->mark->check_in ? $r->mark->check_in : $r->start)
                <tr data-search="{{ mb_strtolower($e->name.' '.$e->code) }}" @class(['hr-late' => $r->red])>
                    <td><div class="hr-emp"><span class="hr-av">@if ($e->photo_path)<img src="{{ route('staff.payroll.employee.photo', [$counter->branch, $e->id]) }}" alt="">@else{{ mb_strtoupper(mb_substr($e->name, 0, 1)) }}@endif</span><div><b>{{ $e->name }}</b><small>{{ $e->code }} · {{ $e->designation }}</small></div></div></td>
                    <td>{{ $t12($r->start) }}</td>
                    @if ($counter->can('payroll.attendance') && ! $future)
                        <td><form method="POST" action="{{ route('staff.payroll.attendance', $counter->branch) }}" class="hr-att" data-start="{{ $r->start }}" id="att-{{ $e->id }}">@csrf
                            <input type="hidden" name="employee_id" value="{{ $e->id }}"><input type="hidden" name="work_date" value="{{ $date }}"><input type="hidden" name="back" value="attendance">
                            <div class="hr-entry"><span class="hr-step"><button type="button" data-step="-5" aria-label="5 minutes earlier">−</button><input type="time" name="check_in" value="{{ $shown }}" aria-label="Entry time {{ $e->name }}"><button type="button" data-step="5" aria-label="5 minutes later">+</button></span></div>
                            <div class="hr-chips">@foreach ([0 => 'On time', 5 => '+5 min', 10 => '+10 min', 15 => '+15 min', 30 => '+30 min', 60 => '+60 min'] as $n => $label)<button type="button" class="hr-chip {{ $n >= $rules['red'] ? 'red' : '' }}" data-late="{{ $n }}">{{ $label }}</button>@endforeach</div>
                            @if ($r->mark)<input name="reason" placeholder="Reason for the correction" maxlength="250" required>@endif
                        </form></td>
                        <td>@include('payroll.attendance-status', ['r' => $r, 'rules' => $rules, 't12' => $t12])</td>
                        <td class="r"><div class="hr-row-actions"><button type="submit" form="att-{{ $e->id }}" name="status" value="present">Present</button><button type="submit" form="att-{{ $e->id }}" name="status" value="absent" class="danger">Absent</button></div></td>
                    @else
                        <td>{{ $r->mark && $r->mark->check_in ? $t12($r->mark->check_in) : '—' }}</td>
                        <td>@include('payroll.attendance-status', ['r' => $r, 'rules' => $rules, 't12' => $t12])</td><td></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="5">No employees to mark on this day.</td></tr>
            @endforelse
        </tbody></table>
    </div>
@endsection
