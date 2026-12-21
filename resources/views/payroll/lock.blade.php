@extends('layout')
@section('title', 'Salary password')
@section('content')
    @include('payroll.nav')
    <div class="hr-lockbox">
        <h2>{{ $open ? 'Salary is unlocked' : 'Salary is locked' }}</h2>
        @if ($open)
            <p>You can see salary figures now. They lock again after a few minutes without activity.</p>
            <form method="POST" action="{{ route('staff.payroll.lock.now', $counter->branch) }}">@csrf<button type="submit" class="hr-btn o">Lock now</button></form>
        @elseif (! $isSet)
            <p>No salary password is set yet. @if ($counter->staff->role === 'owner')<a href="{{ route('staff.payroll.settings', [$counter->branch, 'privacy']) }}">Set it in HR settings.</a>@else Ask the owner to set it.@endif</p>
        @else
            <p>Enter the salary password to continue. This is not your login password.</p>
            <form method="POST" action="{{ route('staff.payroll.unlock', $counter->branch) }}">@csrf
                <input type="password" name="password" placeholder="Salary password" autocomplete="off" autofocus required aria-label="Salary password">
                <p><button type="submit" class="hr-btn">Unlock</button></p>
            </form>
        @endif
    </div>
@endsection
