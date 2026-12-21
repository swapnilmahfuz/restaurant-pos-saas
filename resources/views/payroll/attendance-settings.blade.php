@extends('layout')
@section('title', 'Attendance settings')
@section('content')
    @include('payroll.nav')
    <div class="hr-bar"><div><h2 class="sr-only">Attendance settings</h2><p>Owner only.</p></div></div>
    <form method="POST" class="hr-card" action="{{ route('staff.payroll.attendance.settings.save', $counter->branch) }}">@csrf
        <div class="hr-form">
            <label>Default start time (when no roster or shift)<input type="time" name="start" value="{{ old('start', $rules['start']) }}" required></label>
            <label>Grace period, minutes that are not counted as late<input type="number" name="grace" min="0" max="30" value="{{ old('grace', $rules['grace']) }}" required></label>
            <label>Mark in red when late by<select name="red">@foreach ($red as $m)<option value="{{ $m }}" @selected((int) old('red', $rules['red']) === $m)>{{ $m }} minutes or more</option>@endforeach</select></label>
        </div>
        <p class="hint">Late minutes are counted from the start time. Arriving within the grace period is on time. Late does not cut salary: it is only counted and shown in the attendance report.</p>
        <p><button type="submit">Save</button></p>
    </form>
@endsection
