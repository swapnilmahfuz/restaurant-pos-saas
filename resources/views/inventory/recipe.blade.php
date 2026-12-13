@extends('layout')
@section('title', $recipe->name)
@section('content')
    @include('inventory.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($yunit = $recipe->kind === 'dish' ? 'pc' : $recipe->yield_unit)
    <p><a href="{{ route('staff.inventory.recipes', $counter->branch) }}">All recipes</a></p>
    <h2>{{ $recipe->name }} <small>{{ $recipe->kind === 'dish' ? 'Dish' : 'Prep item' }}</small></h2>
    @if ($price) <p>Menu price {{ $m((int) $price) }}</p>@endif
    @foreach ($versions as $v)
        <section>
            <h3>Version {{ $v->version_no }} · {{ $statuses[$v->status] }} <small>{{ $v->branch_id ? 'this branch only' : 'all branches' }}@if ($active && $active->id === $v->id) · in use here @endif</small></h3>
            <p>Makes {{ \App\Domain\Inventory\Units::show((int) $v->yield_milli, $recipe->kind === 'dish' ? 'portion' : $recipe->yield_unit) }} · waste allowance {{ rtrim(rtrim(number_format($v->waste_bp / 100, 2), '0'), '.') }}%
                @if ($v->cost !== null) · estimated cost {{ $m($v->cost) }} per {{ $recipe->kind === 'dish' ? 'portion' : 'batch' }}@if ($price && $price > 0) ({{ number_format($v->cost * 100 / $price, 1) }}% of price)@endif
                @elseif (isset($v->cost_error)) · cannot be costed: {{ $v->cost_error }}@endif</p>
            @if ($v->note)<p>{{ $v->note }}</p>@endif
            @if ($v->decision_note)<p>Decision note: {{ $v->decision_note }}</p>@endif
            <ul>
                @foreach ($v->lines as $line)
                    <li>{{ $line->ingredient ?? $line->sub_name.' (prep)' }} · {{ \App\Domain\Inventory\Units::show((int) $line->quantity_milli, $line->ingredient_unit ?? $line->sub_unit) }}
                        @if ($v->status === 'draft' && $counter->can('inventory.recipes'))
                            <form method="POST" action="{{ route('staff.inventory.lines.remove', [$counter->branch, $recipe->id, $v->id, $line->id]) }}">@csrf<button type="submit">Remove</button></form>
                        @endif</li>
                @endforeach
            </ul>
            @if ($v->status === 'draft' && $counter->can('inventory.recipes'))
                <form method="POST" action="{{ route('staff.inventory.versions.save', [$counter->branch, $recipe->id, $v->id]) }}">@csrf
                    <label>Yield <input name="yield" value="{{ rtrim(rtrim(number_format($v->yield_milli / 1000, 3, '.', ''), '0'), '.') }}" inputmode="decimal" required> {{ $recipe->kind === 'dish' ? 'portions' : $recipe->yield_unit }}</label>
                    <input type="hidden" name="yield_unit" value="{{ $yunit }}">
                    <label>Waste allowance % <input name="waste" value="{{ rtrim(rtrim(number_format($v->waste_bp / 100, 2, '.', ''), '0'), '.') ?: 0 }}" inputmode="decimal"></label>
                    <label>Note <input name="note" value="{{ $v->note }}" maxlength="250"></label>
                    <button type="submit">Save</button>
                </form>
                <form method="POST" action="{{ route('staff.inventory.lines.add', [$counter->branch, $recipe->id, $v->id]) }}">@csrf
                    <label>Ingredient <select name="ingredient_id">@foreach ($ingredients as $i)<option value="{{ $i->id }}">{{ $i->name }} ({{ $i->base_unit }})</option>@endforeach</select></label>
                    <input type="hidden" name="source" value="ingredient">
                    <input name="quantity" inputmode="decimal" required aria-label="Quantity"><select name="unit" aria-label="Unit">@foreach (array_keys($units) as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select>
                    <button type="submit">Add ingredient</button>
                </form>
                @if ($preps->isNotEmpty())
                    <form method="POST" action="{{ route('staff.inventory.lines.add', [$counter->branch, $recipe->id, $v->id]) }}">@csrf
                        <label>Prep item <select name="sub_recipe_id">@foreach ($preps as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ $p->yield_unit }})</option>@endforeach</select></label>
                        <input type="hidden" name="source" value="prep">
                        <input name="quantity" inputmode="decimal" required aria-label="Quantity"><select name="unit" aria-label="Unit">@foreach (array_keys($units) as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select>
                        <button type="submit">Add prep item</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('staff.inventory.versions.step', [$counter->branch, $recipe->id, $v->id, 'submit']) }}">@csrf<button type="submit">Submit for approval</button></form>
            @endif
            @if ($v->status === 'pending' && $counter->can('inventory.approve'))
                <form method="POST" action="{{ route('staff.inventory.versions.step', [$counter->branch, $recipe->id, $v->id, 'approve']) }}">@csrf<button type="submit">Approve</button></form>
                <form method="POST" action="{{ route('staff.inventory.versions.step', [$counter->branch, $recipe->id, $v->id, 'reject']) }}">@csrf
                    <label>Reason <input name="note" maxlength="250" required></label><button type="submit">Reject</button></form>
            @endif
            @if ($counter->can('inventory.recipes') && ! in_array($v->status, ['draft', 'pending'], true) && $loop->first)
                <form method="POST" action="{{ route('staff.inventory.versions.new', [$counter->branch, $recipe->id]) }}">@csrf
                    <input type="hidden" name="copy" value="{{ $v->id }}">
                    @if ($counter->manages())<label class="option"><input type="checkbox" name="all_branches" value="1" @checked(! $v->branch_id)> For all branches</label>@endif
                    <button type="submit">Start a new version from this one</button>
                </form>
            @endif
        </section>
    @endforeach
@endsection
