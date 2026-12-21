@extends('layout')
@section('title', 'Attendance report')
@section('content')
    @include('payroll.nav')
    @php($t12 = fn (?string $t) => $t ? \Illuminate\Support\Carbon::createFromFormat('H:i', $t)->format('g:i A') : '—')
    <div class="hr-bar">
        <div><h2 class="sr-only">Attendance report</h2><p>Day by day. Red = {{ $rules['red'] }} minutes or more late. Arriving within {{ $rules['grace'] }} minutes of the start time is on time. Lateness does not change salary.</p></div>
        @if ($counter->can('payroll.export'))<a class="hr-btn o" href="{{ route('staff.payroll.export', [$counter->branch, 'attendance', 'month' => $view === 'month' ? $month : substr($date, 0, 7)]) }}">Excel</a>@endif
    </div>
    <div class="hr-tabs"><a href="{{ route('staff.payroll.attendance.report', [$counter->branch, 'view' => 'day']) }}" @if ($view === 'day') aria-current="page" @endif>Day wise</a><a href="{{ route('staff.payroll.attendance.report', [$counter->branch, 'view' => 'month']) }}" @if ($view === 'month') aria-current="page" @endif>Month summary</a></div>
    <div class="hr-card">
        <form method="GET" class="hr-tools"><input type="hidden" name="view" value="{{ $view }}">
            @if ($view === 'day')<label>Date <input type="date" name="date" value="{{ $date }}" data-autosubmit-input></label>@else<label>Month <input type="month" name="month" value="{{ $month }}" data-autosubmit-input></label>@endif
            <input type="search" data-filter="rep-table" placeholder="Search by name or ID" aria-label="Search the report"><noscript><button type="submit">Show</button></noscript>
        </form>
        @if ($view === 'day')
            <table class="hr-table" id="rep-table"><thead><tr><th>Employee</th><th>Start</th><th>Entry</th><th class="r">Late (min)</th><th>Status</th></tr></thead><tbody>
                @forelse ($rows as $r)
                    <tr data-search="{{ mb_strtolower($r->employee->name.' '.$r->employee->code) }}" @class(['hr-late' => $r->red])><td><b>{{ $r->employee->name }}</b><br><small>{{ $r->employee->code }}</small></td><td>{{ $t12($r->start) }}</td><td>{{ $r->mark && $r->mark->status !== 'absent' ? $t12($r->mark->check_in) : '—' }}</td><td class="r">{{ $r->late ?: '—' }}</td><td>@include('payroll.attendance-status', ['r' => $r, 'rules' => $rules, 't12' => $t12])</td></tr>
                @empty
                    <tr><td colspan="5">No employees on this day.</td></tr>
                @endforelse
            </tbody></table>
        @else
            <table class="hr-table" id="rep-table"><thead><tr><th>Employee</th><th class="r">Present</th><th class="r">Absent</th><th class="r">Late days</th><th class="r">Late {{ $rules['red'] }}+ min</th><th class="r">Total late minutes</th></tr></thead><tbody>
                @forelse ($summary as $s)
                    <tr data-search="{{ mb_strtolower($s->employee->name.' '.$s->employee->code) }}"><td><b>{{ $s->employee->name }}</b><br><small>{{ $s->employee->code }}</small></td><td class="r">{{ $s->present }}</td><td class="r">{{ $s->absent }}</td><td class="r">{{ $s->late_days }}</td><td class="r {{ $s->red_days ? 'hr-red' : '' }}">{{ $s->red_days ?: '—' }}</td><td class="r"><b>{{ $s->late_minutes }}</b></td></tr>
                @empty
                    <tr><td colspan="6">No attendance this month.</td></tr>
                @endforelse
            </tbody></table>
        @endif
    </div>
@endsection
