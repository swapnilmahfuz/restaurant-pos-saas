@extends('layout')
@section('title', 'Employees')
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <table><thead><tr><th>Name</th><th>Role</th><th>Main branch</th><th>Joined</th>@if ($counter->can('payroll.salary'))<th>Salary</th>@endif<th>Active</th></tr></thead><tbody>
        @forelse ($employees as $e)
            <tr><td><a href="{{ route('staff.payroll.employee', [$counter->branch, $e->id]) }}">{{ $e->name }}</a></td><td>{{ $e->designation }}</td><td>{{ $branches[$e->primary_branch_id] ?? '' }}</td><td>{{ substr($e->joined_on, 0, 10) }}</td>
                @if ($counter->can('payroll.salary'))<td>{{ $m((int) $e->salary_minor) }}</td>@endif<td>{{ $e->is_active ? 'Yes' : 'No' }}</td></tr>
        @empty
            <tr><td colspan="6">No employees yet.</td></tr>
        @endforelse
    </tbody></table>
    @if ($counter->can('payroll.employees'))<p><a href="{{ route('staff.payroll.employee.new', $counter->branch) }}">Add an employee</a></p>@endif
    @if ($counter->can('payroll.export'))<p><a href="{{ route('staff.payroll.export', [$counter->branch, 'employees']) }}">Employee list (.xlsx)</a> · <a href="{{ route('staff.payroll.export', [$counter->branch, 'attendance', 'month' => now('Asia/Dhaka')->format('Y-m')]) }}">This month's attendance (.xlsx)</a></p>@endif
@endsection
