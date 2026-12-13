<nav class="pos-nav" aria-label="Inventory workspace">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.inventory.index', $counter->branch) }}">Stock</a>
    <a href="{{ route('staff.inventory.ingredients', $counter->branch) }}">Ingredients</a>
    <a href="{{ route('staff.inventory.recipes', $counter->branch) }}">Recipes</a>
    <a href="{{ route('staff.inventory.ledger', $counter->branch) }}">Ledger</a>
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Stock and recipes here are test data.</p>
@endif
