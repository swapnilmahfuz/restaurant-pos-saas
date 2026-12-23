@extends('layout')
@section('title', 'Supplier days')
@section('content')
    @include('procurement.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <p class="muted">Choose who supplies an ingredient on which days of the month. When a purchase order is suggested for a date, the supplier of that day is filled in. You can still change the supplier before the order is issued.</p>
    @if ($ingredients->isEmpty())
        <p>No ingredients yet. Add ingredients first.</p>
    @else
        <form method="GET" action="{{ route('staff.procurement.plan', $counter->branch) }}" class="plan-pick">
            <label>Ingredient
                <select name="ingredient">@foreach ($ingredients as $i)<option value="{{ $i->id }}" @selected($chosen && $chosen->id === $i->id)>{{ $i->name }}</option>@endforeach</select>
            </label>
            <button type="submit">Show</button>
        </form>
        @if ($chosen)
            @php($names = collect($days)->filter()->unique()->values()->flip())
            <section class="plan-card">
                <h3>{{ $chosen->name }}: day of the month</h3>
                <div class="plan-cal" role="list">
                    @foreach ($days as $day => $name)
                        <span role="listitem" @class(['plan-day', 'sup-'.(($names[$name] ?? 0) % 6) => $name !== null, 'plan-none' => $name === null]) title="{{ $name ?? 'No supplier chosen' }}">{{ $day }}</span>
                    @endforeach
                </div>
                <p class="legend">
                    @foreach ($names as $name => $index)<span class="plan-key"><i class="plan-day sup-{{ $index % 6 }}"></i>{{ $name }}</span>@endforeach
                    @if (collect($days)->contains(null))<span class="plan-key"><i class="plan-day plan-none"></i>No supplier chosen</span>@endif
                </p>
                <p class="muted">Days not covered by a rule use the preferred supplier{{ $preferred ? ' ('.$preferred->supplier.')' : ', but none is set' }}. Day 31 also covers the last day of shorter months.</p>
            </section>
            <section class="plan-card">
                <h3>Rules</h3>
                <table>
                    <thead><tr><th>Supplier</th><th>Days of the month</th><th>Applies to</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($rules as $rule)
                            <tr>
                                <td>{{ $rule->supplier }}</td><td>{{ $rule->day_from }} to {{ $rule->day_to }}</td><td>{{ $rule->branch_id === null ? 'Whole restaurant' : 'This branch' }}</td>
                                <td>@if ($counter->can('procurement.suppliers') && ($rule->branch_id !== null || in_array($counter->staff->role, ['owner', 'procurement'], true)))
                                    <form method="POST" action="{{ route('staff.procurement.plan.remove', [$counter->branch, $rule->id]) }}">@csrf<button type="submit" class="secondary">Remove</button></form>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="4">No day rules yet. The preferred supplier is used every day.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
            @if ($counter->can('procurement.suppliers'))
                <section class="plan-card">
                    <h3>Give days to a supplier</h3>
                    @if ($suppliers->isEmpty())
                        <p>No supplier lists {{ $chosen->name }} yet. Open a supplier and add it under "Add or change what this supplier sells".</p>
                    @else
                        <form method="POST" action="{{ route('staff.procurement.plan.save', $counter->branch) }}" class="plan-form">@csrf
                            <input type="hidden" name="ingredient_id" value="{{ $chosen->id }}">
                            <label>Supplier <select name="supplier_id">@foreach ($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }} ({{ $m((int) $s->price_minor) }}, {{ $s->lead_days }} day lead)</option>@endforeach</select></label>
                            <label>From day <input type="number" name="day_from" min="1" max="31" value="1" required></label>
                            <label>To day <input type="number" name="day_to" min="1" max="31" value="25" required></label>
                            <label>Applies to
                                <select name="scope"><option value="branch">This branch only</option>@if (in_array($counter->staff->role, ['owner', 'procurement'], true))<option value="restaurant">Whole restaurant</option>@endif</select>
                            </label>
                            <button type="submit">Save days</button>
                        </form>
                    @endif
                </section>
            @endif
        @endif
    @endif
@endsection
