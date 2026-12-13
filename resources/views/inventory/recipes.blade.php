@extends('layout')
@section('title', 'Recipes')
@section('content')
    @include('inventory.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <table>
        <thead><tr><th>Recipe</th><th>Type</th><th>Approved version</th><th>Cost</th><th>Food cost</th></tr></thead>
        <tbody>
            @forelse ($list as $r)
                @php($info = $costs[$r->id])
                <tr>
                    <td><a href="{{ route('staff.inventory.recipe', [$counter->branch, $r->id]) }}">{{ $r->name }}</a></td>
                    <td>{{ $r->kind === 'dish' ? 'Dish' : 'Prep item ('.$r->yield_unit.')' }}</td>
                    <td>{{ $info ? 'v'.$info[0]->version_no.($info[0]->branch_id ? ' (this branch)' : '') : 'None yet' }}</td>
                    <td>{{ $info && $info[1] !== null ? $m($info[1]) : '—' }}</td>
                    <td>{{ $info && $info[1] !== null && $r->price_minor ? number_format($info[1] * 100 / $r->price_minor, 1).'%' : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No recipes yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->can('inventory.recipes'))
        <section><h2>New recipe</h2>
            <form method="POST" action="{{ route('staff.inventory.recipes.store', $counter->branch) }}">@csrf
                <label>Name <input name="name" maxlength="120" required></label>
                <label>Type <select name="kind"><option value="dish">Dish sold on the menu</option><option value="prep">Prep item (sauce, dough) used in other recipes</option></select></label>
                <label>Menu item (dishes) <select name="product_id"><option value="">—</option>@foreach ($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label>
                <label>Output unit (prep items) <select name="yield_unit">@foreach ($bases as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                @if ($counter->manages())<label class="option"><input type="checkbox" name="all_branches" value="1"> First version applies to all branches (otherwise only this branch)</label>@endif
                <button type="submit">Create and start a draft</button>
            </form>
        </section>
    @endif
@endsection
