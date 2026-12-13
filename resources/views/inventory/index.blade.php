@extends('layout')
@section('title', 'Stock · '.$counter->branch->name)
@section('content')
    @include('inventory.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <p>Consumption from recipes: <strong>{{ \App\Domain\Inventory\Consumption::TRIGGERS[$counter->branch->inventory_trigger] }}</strong>. The owner chooses this in POS settings.</p>
    <table>
        <thead><tr><th>Ingredient</th><th>On hand</th><th>Value</th><th>Actions</th></tr></thead>
        <tbody>
            @forelse ($ingredients->where('is_active', true) as $i)
                @php($qty = $onHand[$i->id] ?? 0)
                <tr>
                    <td>{{ $i->name }}</td>
                    <td>{{ \App\Domain\Inventory\Units::show($qty, $i->base_unit) }}@if ($qty < 0) <strong>(negative: count it)</strong>@endif</td>
                    <td>{{ $m(\App\Domain\Inventory\Units::cost([$qty, 1], (int) $i->cost_minor, $i->base_unit)) }}</td>
                    <td>
                        @if ($counter->can('inventory.receive'))
                            <details><summary>Receive</summary>
                                <form method="POST" action="{{ route('staff.inventory.receive', $counter->branch) }}">@csrf
                                    <input type="hidden" name="key" value="{{ Str::uuid() }}"><input type="hidden" name="ingredient_id" value="{{ $i->id }}">
                                    <input name="quantity" inputmode="decimal" required aria-label="Quantity received">@include('inventory.units', ['base' => $i->base_unit])
                                    <label>Cost per {{ \App\Domain\Inventory\Units::per($i->base_unit) }} <input name="unit_cost" inputmode="decimal"></label>
                                    <label>Invoice or note <input name="reference" maxlength="120"></label>
                                    <button type="submit">Save receipt</button>
                                </form></details>
                        @endif
                        @if ($counter->can('inventory.adjust'))
                            <details><summary>Waste</summary>
                                <form method="POST" action="{{ route('staff.inventory.waste', $counter->branch) }}">@csrf
                                    <input type="hidden" name="key" value="{{ Str::uuid() }}"><input type="hidden" name="ingredient_id" value="{{ $i->id }}">
                                    <input name="quantity" inputmode="decimal" required aria-label="Quantity wasted">@include('inventory.units', ['base' => $i->base_unit])
                                    <select name="category">@foreach ($waste as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select>
                                    <label>Note <input name="note" maxlength="200"></label>
                                    <button type="submit">Record waste</button>
                                </form></details>
                            <details><summary>Count</summary>
                                <form method="POST" action="{{ route('staff.inventory.count', $counter->branch) }}">@csrf
                                    <input type="hidden" name="key" value="{{ Str::uuid() }}"><input type="hidden" name="ingredient_id" value="{{ $i->id }}">
                                    <label>Counted <input name="quantity" inputmode="decimal" required></label>@include('inventory.units', ['base' => $i->base_unit])
                                    <label>Reason <input name="reason" maxlength="250" required></label>
                                    <button type="submit">Correct stock</button>
                                </form></details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">No ingredients yet. Add them under Ingredients.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->can('inventory.export'))
        <p><a href="{{ route('staff.inventory.export', [$counter->branch, 'stock']) }}">Stock on hand (.xlsx)</a> · <a href="{{ route('staff.inventory.export', [$counter->branch, 'ledger']) }}">Ledger (.xlsx)</a> · <a href="{{ route('staff.inventory.export', [$counter->branch, 'recipes']) }}">Recipe costs (.xlsx)</a></p>
    @endif
@endsection
