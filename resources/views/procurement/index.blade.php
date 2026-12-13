@extends('layout')
@section('title', 'Reorder · '.$counter->branch->name)
@section('content')
    @include('procurement.nav')
    <p>Estimates from this branch's recorded stock use (the owner must pick when recipes use up stock in POS settings). Every row shows its assumptions.</p>
    <table>
        <thead><tr><th>Ingredient</th><th>On hand</th><th>Status</th><th>Order by</th><th>Suggested quantity</th><th>Confidence</th><th>Assumptions</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                @php($i = $row['ingredient'])
                <tr>
                    <td>{{ $i->name }}</td><td>{{ \App\Domain\Inventory\Units::show($row['have'], $i->base_unit) }}</td>
                    <td><strong>{{ $labels[$row['status']] }}</strong></td><td>{{ $row['order_on'] ?? '—' }}</td>
                    <td>{{ $row['quantity'] > 0 ? \App\Domain\Inventory\Units::show($row['quantity'], $i->base_unit) : '—' }}</td><td>{{ ucfirst($row['confidence']) }}</td>
                    <td><details><summary>Why</summary><ul>@foreach ($row['assumptions'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                        @if ($counter->can('procurement.suppliers'))
                            <form method="POST" action="{{ route('staff.procurement.safety', $counter->branch) }}">@csrf
                                <input type="hidden" name="ingredient_id" value="{{ $i->id }}">
                                <label>Safety buffer <input name="quantity" value="0" inputmode="decimal" required></label>
                                <select name="unit" aria-label="Unit">@foreach (array_keys(array_filter($units ?? \App\Domain\Inventory\Units::UNITS, fn ($u) => $u[0] === $i->base_unit)) as $code)<option>{{ $code }}</option>@endforeach</select>
                                <button type="submit">Save buffer</button>
                            </form>
                        @endif</details></td>
                </tr>
            @empty
                <tr><td colspan="7">Add ingredients first.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->can('procurement.request'))
        <form method="POST" action="{{ route('staff.procurement.requisitions.store', $counter->branch) }}">@csrf
            <input type="hidden" name="from_warnings" value="1">
            <button type="submit">Start a requisition from "Order now" and "Stockout risk" rows</button>
        </form>
    @endif
@endsection
