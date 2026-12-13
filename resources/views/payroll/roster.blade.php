@extends('layout')
@section('title', 'Roster and attendance')
@section('content')
    @include('payroll.nav')
    <p><a href="{{ route('staff.payroll.roster', [$counter->branch, 'week' => $start->copy()->subWeek()->toDateString()]) }}">Previous week</a> · Week of {{ $start->toDateString() }} · <a href="{{ route('staff.payroll.roster', [$counter->branch, 'week' => $start->copy()->addWeek()->toDateString()]) }}">Next week</a></p>
    <table><thead><tr><th>Employee</th>@foreach ($days as $day)<th>{{ $day->format('D d') }}@if ($holidays->has($day->toDateString())) <small>({{ $holidays[$day->toDateString()] }})</small>@endif</th>@endforeach</tr></thead><tbody>
        @foreach ($employees as $e)
            <tr><td>{{ $e->name }}</td>
                @foreach ($days as $day)
                    @php($date = $day->toDateString())
                    @php($entry = $entries->get($e->id.'|'.$date))
                    @php($att = $attendance->get($e->id.'|'.$date))
                    <td>
                        {{ $entry ? ($entry->is_off ? 'Off' : $entry->shift) : '—' }}<br>
                        @if ($att)<strong>{{ ucfirst($att->status) }}</strong>@endif
                        @if ($counter->can('payroll.roster'))
                            <form method="POST" action="{{ route('staff.payroll.roster.set', $counter->branch) }}">@csrf
                                <input type="hidden" name="employee_id" value="{{ $e->id }}"><input type="hidden" name="work_date" value="{{ $date }}">
                                <select name="shift_id" aria-label="Shift {{ $e->name }} {{ $date }}"><option value="off">Off</option>@foreach ($shifts as $shift)<option value="{{ $shift->id }}" @selected($entry && (int) $entry->shift_id === (int) $shift->id)>{{ $shift->name }}</option>@endforeach</select><button type="submit">Set</button>
                            </form>
                        @endif
                        @if ($counter->can('payroll.attendance') && $date <= now('Asia/Dhaka')->toDateString())
                            <form method="POST" action="{{ route('staff.payroll.attendance', $counter->branch) }}">@csrf
                                <input type="hidden" name="employee_id" value="{{ $e->id }}"><input type="hidden" name="work_date" value="{{ $date }}">
                                <select name="status" aria-label="Attendance {{ $e->name }} {{ $date }}">@foreach (['present' => 'Present', 'absent' => 'Absent', 'half' => 'Half day'] as $code => $label)<option value="{{ $code }}" @selected($att && $att->status === $code)>{{ $label }}</option>@endforeach</select>
                                @if ($att)<input name="reason" placeholder="Reason for correction" maxlength="250" required>@endif
                                <button type="submit">Mark</button>
                            </form>
                        @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
    </tbody></table>
    @if ($counter->can('payroll.roster'))
        <section><h2>New shift</h2>
            <form method="POST" action="{{ route('staff.payroll.shift', $counter->branch) }}">@csrf
                <label>Name <input name="name" maxlength="40" required></label><label>From <input type="time" name="starts_at" required></label><label>To <input type="time" name="ends_at" required></label><button type="submit">Add shift</button>
            </form></section>
    @endif
    @if ($counter->can('payroll.employees'))
        <section><h2>Holiday (all branches)</h2>
            <form method="POST" action="{{ route('staff.payroll.holiday', $counter->branch) }}">@csrf
                <label>Date <input type="date" name="holiday_on" required></label><label>Name <input name="name" maxlength="80" required></label><button type="submit">Add holiday</button>
            </form></section>
    @endif
@endsection
