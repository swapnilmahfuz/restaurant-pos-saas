<nav class="pos-nav" aria-label="Reservations workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.reservations.index', $counter->branch) }}">Reservations</a>
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Reservations and advances here are test data.</p>
@endif
