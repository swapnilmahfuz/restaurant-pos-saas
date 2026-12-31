@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Payments and refunds are simulated.</p>
@endif
@if (request()->routeIs('staff.pos.sold') || (request()->routeIs('staff.pos.history') && request()->query('status') !== 'open'))
    <nav class="history-tabs" aria-label="Order History">
        <a href="{{ route('staff.pos.history', $counter->branch) }}" @if (request()->routeIs('staff.pos.history')) aria-current="page" @endif>Orders</a>
        <a href="{{ route('staff.pos.sold', $counter->branch) }}" @if (request()->routeIs('staff.pos.sold')) aria-current="page" @endif>Items sold</a>
    </nav>
@endif
