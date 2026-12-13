<nav class="pos-nav" aria-label="HR workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.payroll.index', $counter->branch) }}">Employees</a>
    <a href="{{ route('staff.payroll.roster', $counter->branch) }}">Roster and attendance</a>
    <a href="{{ route('staff.payroll.leaves', $counter->branch) }}">Leave</a>
    @if ($counter->can('payroll.run'))<a href="{{ route('staff.payroll.runs', $counter->branch) }}">Payroll</a>@endif
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · HR data here is test data.</p>
@endif
