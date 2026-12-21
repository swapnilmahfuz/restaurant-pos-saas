@extends('layout')
@section('title', 'Employees')
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($status = request('status', 'active'))
    @php($shown = $employees->filter(fn ($e) => $status === 'all' || ($status === 'active') === (bool) $e->is_active))
    <div class="hr-bar">
        <div><h2 class="sr-only">Employees</h2><p>Everyone who works here, with or without a POS login.</p></div>
        @if ($counter->can('payroll.employees'))
            <div class="hr-actions"><a class="hr-btn o" href="{{ route('staff.payroll.bulk', $counter->branch) }}">Bulk upload</a><a class="hr-btn" href="{{ route('staff.payroll.employee.new', $counter->branch) }}">+ Add employee</a></div>
        @endif
    </div>
    <div class="hr-kpis">
        <div class="hr-kpi"><small>Active employees</small><b>{{ $employees->where('is_active', true)->count() }}</b></div>
        <div class="hr-kpi"><small>Monthly gross</small><b>@if ($unlocked){{ $m((int) $employees->where('is_active', true)->sum('salary_minor')) }}@else<span class="hr-masked">৳ ••••</span>@endif</b></div>
        <div class="hr-kpi"><small>Inactive</small><b>{{ $employees->where('is_active', false)->count() }}</b></div>
        <div class="hr-kpi"><small>Branch</small><b>{{ $counter->branch->name }}</b></div>
    </div>
    <div class="hr-card">
        <form method="GET" class="hr-tools">
            <input type="search" id="emp-q" data-filter="emp-table" placeholder="Search by name, ID or designation" aria-label="Search employees">
            <select name="status" aria-label="Status" data-autosubmit><option value="active" @selected($status === 'active')>Active</option><option value="inactive" @selected($status === 'inactive')>Inactive</option><option value="all" @selected($status === 'all')>All</option></select>
            <noscript><button type="submit">Filter</button></noscript>
        </form>
        <table class="hr-table" id="emp-table"><thead><tr><th>Employee</th><th>ID</th><th>Designation</th><th>Blood</th><th class="r">Gross salary</th><th>Status</th><th class="r">Actions</th></tr></thead><tbody>
            @forelse ($shown as $e)
                <tr data-search="{{ mb_strtolower($e->name.' '.$e->code.' '.$e->designation) }}" @class(['off' => ! $e->is_active])>
                    <td><div class="hr-emp"><span class="hr-av">@if ($e->photo_path)<img src="{{ route('staff.payroll.employee.photo', [$counter->branch, $e->id]) }}" alt="">@else{{ mb_strtoupper(mb_substr($e->name, 0, 1)) }}@endif</span><div><b><a href="{{ route('staff.payroll.employee', [$counter->branch, $e->id]) }}">{{ $e->name }}</a></b><small>{{ $e->phone }}</small></div></div></td>
                    <td>{{ $e->code }}</td><td>{{ $e->designation }}</td><td>{{ $e->blood_group }}</td>
                    <td class="r">@if ($unlocked){{ $m((int) $e->salary_minor) }}@else<span class="hr-masked">৳ ••••</span>@endif</td>
                    <td><span class="hr-pill {{ $e->is_active ? 'ok' : '' }}">{{ $e->is_active ? 'Active' : 'Inactive' }}</span></td>
                    <td><div class="hr-row-actions">
                        @if ($counter->can('payroll.export'))<a class="hr-btn s o" href="{{ route('staff.payroll.employee.card', [$counter->branch, $e->id]) }}">ID card</a>@endif
                        @if ($counter->can('payroll.employees'))
                            <form method="POST" action="{{ route('staff.payroll.employee.status', [$counter->branch, $e->id, $e->is_active ? 'deactivate' : 'activate']) }}">@csrf<button type="submit" class="secondary">{{ $e->is_active ? 'Deactivate' : 'Activate' }}</button></form>
                            <form method="POST" data-confirm="Delete {{ $e->name }} permanently? This cannot be undone." action="{{ route('staff.payroll.employee.delete', [$counter->branch, $e->id]) }}">@csrf<button type="submit" class="danger" aria-label="Delete {{ $e->name }}">Delete</button></form>
                        @endif
                    </div></td></tr>
            @empty
                <tr><td colspan="7">No employees here.</td></tr>
            @endforelse
        </tbody></table>
    </div>
    @if ($counter->can('payroll.export'))<p><a href="{{ route('staff.payroll.export', [$counter->branch, 'employees']) }}">Employee list (.xlsx)</a> · <a href="{{ route('staff.payroll.export', [$counter->branch, 'attendance', 'month' => now('Asia/Dhaka')->format('Y-m')]) }}">This month's attendance (.xlsx)</a></p>@endif
@endsection
