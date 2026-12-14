<nav class="pos-nav" aria-label="Tables workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.tables.index', $counter->branch) }}">Tables</a>
    @if ($counter->can('tables.requests'))
        <a href="{{ route('staff.tables.requests', $counter->branch) }}">Guest requests <span id="pending-count" data-url="{{ route('staff.tables.pending', $counter->branch) }}">({{ \App\Domain\Tables\Floor::pendingCount($counter) }})</span></a>
    @endif
    @if ($counter->can('orders.deliver'))
        <a href="{{ route('staff.pos.ready', $counter->branch) }}">Ready to serve</a>
    @endif
    @if ($counter->staff->role !== 'waiter')
        <a href="{{ route('staff.pos.counter', $counter->branch) }}">POS counter</a>
    @endif
</nav>
@if (session('status'))
    <p role="status">{{ session('status') }}</p>
@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Payments and refunds are simulated.</p>
@endif
<script src="{{ asset('tables.js') }}?v={{ @filemtime(public_path('tables.js')) }}" defer></script>
