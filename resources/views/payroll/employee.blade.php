@extends('layout')
@section('title', $employee->name ?? 'New employee')
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <h2>{{ $employee->name ?? 'New employee' }}</h2>
    @if ($counter->can('payroll.employees'))
        <form method="POST" action="{{ route('staff.payroll.employee.save', $counter->branch) }}">@csrf
            <input type="hidden" name="id" value="{{ $employee->id ?? '' }}">
            <label>Name <input name="name" value="{{ old('name', $employee->name ?? '') }}" maxlength="80" required></label>
            <label>Role or title <input name="designation" value="{{ old('designation', $employee->designation ?? '') }}" maxlength="60"></label>
            <label>Attendance device number (optional) <input name="device_user_id" value="{{ old('device_user_id', $employee->device_user_id ?? '') }}" maxlength="40"></label>
            <label>Phone <input name="phone" value="{{ old('phone', $employee->phone ?? '') }}" maxlength="25"></label>
            <label>Joined <input type="date" name="joined_on" value="{{ old('joined_on', isset($employee) ? substr($employee->joined_on, 0, 10) : '') }}" required></label>
            <label>Left (leave blank if still working) <input type="date" name="left_on" value="{{ old('left_on', isset($employee) && $employee->left_on ? substr($employee->left_on, 0, 10) : '') }}"></label>
            @if ($counter->can('payroll.salary'))<label>Monthly salary <input name="salary" value="{{ isset($employee) ? $m((int) $employee->salary_minor) : '' }}" inputmode="decimal"></label>@endif
            <fieldset><legend>Works at</legend>
                @foreach ($branches as $id => $name)<label class="option"><input type="checkbox" name="branches[]" value="{{ $id }}" @checked(in_array((int) $id, $assigned, true))> {{ $name }}</label>@endforeach
            </fieldset>
            <label>Main branch <select name="primary_branch_id">@foreach ($branches as $id => $name)<option value="{{ $id }}" @selected((int) ($employee->primary_branch_id ?? $counter->branch->id) === (int) $id)>{{ $name }}</option>@endforeach</select></label>
            <label>POS login (optional) <select name="staff_id"><option value="">None</option>@foreach ($logins as $login)<option value="{{ $login->id }}" @selected((int) ($employee->staff_id ?? 0) === (int) $login->id)>{{ $login->name }} ({{ $login->role }})</option>@endforeach</select></label>
            <label class="option"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $employee->is_active ?? true))> Active</label>
            <button type="submit">Save</button>
        </form>
    @endif
    @isset($employee)
        <h3>Advances</h3>
        <ul>@forelse ($advances as $a)<li>{{ $a->given_at }} · {{ $m((int) $a->amount_minor) }} over {{ $a->months }} months · recovered {{ $m((int) $a->recovered_minor) }}</li>@empty<li>None.</li>@endforelse</ul>
        @if ($counter->can('payroll.advances') && $employee->is_active)
            <form method="POST" action="{{ route('staff.payroll.advance', [$counter->branch, $employee->id]) }}">@csrf
                <input type="hidden" name="key" value="{{ Str::uuid() }}">
                <label>Amount <input name="amount" inputmode="decimal" required></label><label>Recover over (months) <input type="number" name="months" min="1" max="36" value="1" required></label>
                <label>Method <select name="method">@foreach ($counter->methods() as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach</select></label>
                <label>Reference (non-cash) <input name="reference" maxlength="120"></label><label>Reason <input name="reason" maxlength="250"></label>
                <button type="submit">Give advance</button>
            </form>
        @endif
    @endisset
@endsection
