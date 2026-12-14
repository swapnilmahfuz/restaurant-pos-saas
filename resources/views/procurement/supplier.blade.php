@extends('layout')
@section('title', $supplier->name)
@section('content')
    @include('procurement.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <h2>{{ $supplier->name }}@unless ($supplier->is_active) <small>(inactive)</small>@endunless</h2>
    <table>
        <thead><tr><th>Ingredient</th><th>Lead time</th><th>Package</th><th>Minimum</th><th>Price</th><th>Preferred</th></tr></thead>
        <tbody>
            @forelse ($items as $item)
                <tr><td>{{ $item->ingredient }}</td><td>{{ $item->lead_days }} days</td><td>{{ \App\Domain\Inventory\Units::show((int) $item->pack_milli, $item->base_unit) }}</td><td>{{ $item->min_packs }} packs</td>
                    <td>{{ $m((int) $item->price_minor) }} per {{ \App\Domain\Inventory\Units::per($item->base_unit) }}</td><td>{{ $item->preferred_for ? 'Yes' : '' }}</td></tr>
            @empty
                <tr><td colspan="6">Nothing listed yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->can('procurement.suppliers'))
        <section><h3>Add or change what this supplier sells</h3>
            <form method="POST" action="{{ route('staff.procurement.items.save', [$counter->branch, $supplier->id]) }}">@csrf
                <label>Ingredient <select name="ingredient_id">@foreach ($ingredients as $i)<option value="{{ $i->id }}">{{ $i->name }} ({{ $i->base_unit }})</option>@endforeach</select></label>
                <label>Lead time (days) <input type="number" name="lead_days" min="0" max="60" value="2" required></label>
                <label>Package size <input name="pack" value="1" inputmode="decimal" required></label>
                <select name="pack_unit" aria-label="Package unit">@foreach (array_keys($units) as $code)<option>{{ $code }}</option>@endforeach</select>
                <label>Minimum packs <input type="number" name="min_packs" min="1" value="1" required></label>
                <label>Price per kg, l or piece <input name="price" inputmode="decimal"></label>
                <label class="option"><input type="checkbox" name="preferred" value="1"> Preferred supplier for this ingredient</label>
                <button type="submit">Save</button>
            </form></section>
        <section><h3>Supplier details</h3>
            <form method="POST" action="{{ route('staff.procurement.suppliers.save', $counter->branch) }}">@csrf
                <input type="hidden" name="id" value="{{ $supplier->id }}">
                <label>Name <input name="name" value="{{ $supplier->name }}" maxlength="80" required></label><label>Phone <input name="phone" value="{{ $supplier->phone }}" maxlength="25"></label><label>Notes <input name="notes" value="{{ $supplier->notes }}" maxlength="250"></label>
                <label class="option"><input type="checkbox" name="is_active" value="1" @checked($supplier->is_active)> Active</label>
                <button type="submit">Save supplier</button>
            </form></section>
    @endif
@endsection
