@extends('layout')
@section('title', 'Order ingredients')
@push('head')<link rel="stylesheet" href="{{ asset('css/supply.css') }}?v={{ @filemtime(public_path('css/supply.css')) }}">@endpush
@section('content')
    @include('procurement.nav')
    @php($iso = $day->toDateString())
    <section class="sc-date">
        <form method="GET" action="{{ route('staff.procurement.store', $counter->branch) }}" class="sc-datebar">
            <label>Pick a date <input type="date" name="date" value="{{ $iso }}" min="{{ $today->toDateString() }}" max="{{ $today->copy()->addDays(\App\Domain\Procurement\ChefDemand::HORIZON_DAYS)->toDateString() }}"></label>
            <input type="hidden" name="q" value="{{ $q }}"><input type="hidden" name="category" value="{{ $category }}">
            <button type="submit">Change date</button>
        </form>
        <p class="sc-for">You are ordering for <strong>{{ $day->format('l, j F Y') }}</strong>@if ($day->isSameDay($today->copy()->addDay())) <span class="sc-tag">tomorrow</span>@elseif ($day->isSameDay($today)) <span class="sc-tag">today</span>@endif</p>
    </section>
    <form method="GET" action="{{ route('staff.procurement.store', $counter->branch) }}" class="sc-search">
        <input type="hidden" name="date" value="{{ $iso }}">
        <input type="search" name="q" value="{{ $q }}" placeholder="Search ingredients" aria-label="Search ingredients">
        <select name="category" aria-label="Category"><option value="">All categories</option>@foreach ($categories as $c)<option @selected($category === $c)>{{ $c }}</option>@endforeach<option value="__none" @selected($category === '__none')>No category</option></select>
        <button type="submit">Search</button>
    </form>
    <div class="sc-layout">
        <div class="sc-grid">
            @forelse ($shelf as $item)
                @php($unit = \App\Domain\Procurement\ChefDemand::unit($item->base_unit))
                @php($ask = $item->asked)
                <article class="sc-card @if ($ask) sc-on @endif">
                    <h3>{{ $item->name }}</h3>
                    <p class="sc-cat">{{ $item->category ?? 'No category' }}</p>
                    <p class="sc-stock @if ($item->on_hand <= 0) sc-low @endif">In stock: <strong>{{ \App\Domain\Procurement\ChefDemand::amount($item->on_hand, $item->base_unit) }}</strong></p>
                    @if ($ask && $ask->purchase_order_id)
                        <p class="sc-locked">{{ \App\Domain\Procurement\ChefDemand::amount((int) $ask->quantity_milli, $item->base_unit) }} ordered. Already in a purchase order, ask the Supply Chain Manager to change it.</p>
                    @else
                        <form method="POST" action="{{ route('staff.procurement.store.save', $counter->branch) }}">@csrf
                            <input type="hidden" name="date" value="{{ $iso }}"><input type="hidden" name="ingredient_id" value="{{ $item->id }}"><input type="hidden" name="q" value="{{ $q }}"><input type="hidden" name="category" value="{{ $category }}">
                            <label class="sc-qty"><span class="sr-only">Quantity in {{ $unit }}</span><input name="quantity" inputmode="decimal" placeholder="0" value="{{ $ask ? \App\Domain\Procurement\ChefDemand::plain((int) $ask->quantity_milli, $item->base_unit) : '' }}"><b>{{ $unit }}</b></label>
                            <input name="remarks" maxlength="160" placeholder="Remarks (optional)" value="{{ $ask->remarks ?? '' }}" aria-label="Remarks">
                            <button type="submit">{{ $ask ? 'Update' : 'Add to order' }}</button>
                        </form>
                        @if ($ask)<p class="sc-hint">Clear the quantity and press Update to remove.</p>@endif
                    @endif
                </article>
            @empty
                <p>No ingredients match.</p>
            @endforelse
        </div>
        <aside class="sc-list">
            <h2>Your order for {{ $day->format('j M') }}</h2>
            @forelse ($lines as $line)
                <div class="sc-line"><div><strong>{{ $line->ingredient }}</strong><small>{{ \App\Domain\Procurement\ChefDemand::amount((int) $line->quantity_milli, $line->base_unit) }}@if ($line->remarks) · {{ $line->remarks }}@endif</small></div>
                    <span class="sc-state">{{ \App\Domain\Procurement\ChefDemand::state($line, $line->po_status) }}</span></div>
            @empty
                <p class="sc-hint">Nothing ordered for this date yet.</p>
            @endforelse
        </aside>
    </div>
@endsection
