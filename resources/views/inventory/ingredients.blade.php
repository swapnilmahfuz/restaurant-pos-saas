@extends('layout')
@section('title', 'Ingredients')
@section('content')
    @include('inventory.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <table>
        <thead><tr><th>Ingredient</th><th>Unit</th><th>Cost</th><th>Category</th><th>Active</th><th></th></tr></thead>
        <tbody>
            @foreach ($ingredients as $i)
                <tr>
                    <td>{{ $i->name }}</td><td>{{ $i->base_unit }}</td><td>{{ $m((int) $i->cost_minor) }} per {{ \App\Domain\Inventory\Units::per($i->base_unit) }}</td><td>{{ $i->category }}</td><td>{{ $i->is_active ? 'Yes' : 'No' }}</td>
                    <td>@if ($counter->can('inventory.ingredients'))
                        <details><summary>Edit</summary>
                            <form method="POST" action="{{ route('staff.inventory.ingredients.save', $counter->branch) }}">@csrf
                                <input type="hidden" name="id" value="{{ $i->id }}">
                                <label>Name <input name="name" value="{{ $i->name }}" maxlength="80" required></label>
                                <label>Unit <select name="base_unit">@foreach ($bases as $code => $label)<option value="{{ $code }}" @selected($i->base_unit === $code)>{{ $label }}</option>@endforeach</select></label>
                                <label>Cost per {{ \App\Domain\Inventory\Units::per($i->base_unit) }} <input name="cost" value="{{ $m((int) $i->cost_minor) }}" inputmode="decimal"></label>
                                <label>Category <input name="category" list="ingredient-categories" maxlength="30" value="{{ $i->category ?? '' }}"></label>
                                <label class="option"><input type="checkbox" name="is_active" value="1" @checked($i->is_active)> Active</label>
                                <button type="submit">Save</button>
                            </form></details>
                    @endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($counter->can('inventory.ingredients'))
        <section><h2>New ingredient</h2>
            <form method="POST" action="{{ route('staff.inventory.ingredients.save', $counter->branch) }}">@csrf
                <label>Name <input name="name" maxlength="80" required></label>
                <label>Unit <select name="base_unit">@foreach ($bases as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                <label>Cost per kg, l or piece <input name="cost" inputmode="decimal"></label>
                <label>Category <input name="category" list="ingredient-categories" maxlength="30"></label>
                <button type="submit">Add ingredient</button>
            </form>
            <p><small>Costs are the standard cost used for recipe costing. Receipts keep the price actually paid in the ledger.</small></p>
        </section>
    @endif
<datalist id="ingredient-categories">@foreach (['Meat and fish', 'Vegetables and fruit', 'Dairy and eggs', 'Dry goods', 'Sauces and oils', 'Beverages', 'Packaging', 'Other'] as $c)<option value="{{ $c }}">@endforeach</datalist>
@endsection
