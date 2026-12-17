<nav class="pos-nav" aria-label="POS workspace">
    <a href="{{ route('staff.pos.counter', $counter->branch) }}">New sale</a>
    <a href="{{ route('staff.pos.history', ['branch' => $counter->branch, 'status' => 'open']) }}">Open visits</a>
    <a href="{{ route('staff.pos.history', $counter->branch) }}">Order history</a>
    @if ($counter->service() || \App\Domain\Tables\Floor::hasModule($counter))
        <a href="{{ route('staff.tables.index', $counter->branch) }}">Tables</a>
    @endif
    @if ($counter->can('orders.deliver'))
        <a href="{{ route('staff.pos.ready', $counter->branch) }}">Ready to serve</a>
    @endif
    @if ($counter->staff->role === 'owner')
        <a href="{{ route('staff.pos.complimentary', $counter->branch) }}">Free items</a>
    @endif
    @if ($counter->manages() && ($counter->staff->role === 'owner' || $counter->can('pos.menu')))
        <a href="{{ route('staff.pos.manage', $counter->branch) }}">Menu and settings</a>
    @endif
</nav>
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Payments and refunds are simulated.</p>
@endif
