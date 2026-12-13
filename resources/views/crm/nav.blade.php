<nav class="pos-nav" aria-label="Customers workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.crm.index', $counter->branch) }}">Customers</a>
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Only sandbox visits are shown.</p>
@endif
@if ($counter->staff->role !== 'owner')
    <p><small>You see customers who visited the branches you work in, and only those visits.</small></p>
@endif
