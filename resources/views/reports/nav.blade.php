<nav class="pos-nav" aria-label="Reports workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    @if ($counter->can('reports.view'))
        <a href="{{ route('staff.reports.dashboard', $counter->branch) }}">Sales</a>
        <a href="{{ route('staff.reports.pnl', $counter->branch) }}">Profit and loss</a>
        <a href="{{ route('staff.reports.expenses', $counter->branch) }}">Expenses</a>
    @endif
    @if ($counter->can('reports.cash'))
        <a href="{{ route('staff.reports.cash', $counter->branch) }}">Cash closing</a>
    @endif
    @if ($counter->can('reports.export'))
        <a href="{{ route('staff.reports.export', $counter->branch) }}">Excel reports</a>
    @endif
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Only sandbox sales are shown.</p>
@endif
