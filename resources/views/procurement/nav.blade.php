<nav class="pos-nav" aria-label="Procurement workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.procurement.index', $counter->branch) }}">Reorder</a>
    <a href="{{ route('staff.procurement.suppliers', $counter->branch) }}">Suppliers</a>
    <a href="{{ route('staff.procurement.requisitions', $counter->branch) }}">Requisitions</a>
    <a href="{{ route('staff.procurement.orders', $counter->branch) }}">Orders</a>
    <a href="{{ route('staff.procurement.transfers', $counter->branch) }}">Transfers</a>
    <a href="{{ route('staff.procurement.demand', $counter->branch) }}">Demand notes</a>
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Purchasing data here is test data.</p>
@endif
