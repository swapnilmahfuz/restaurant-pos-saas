@extends('layout')
@section('title', 'Supply desk')
@push('head')<link rel="stylesheet" href="{{ asset('css/supply.css') }}?v={{ @filemtime(public_path('css/supply.css')) }}">@endpush
@section('content')
    @include('procurement.nav')
    @php($iso = $day->toDateString())
    <nav class="sc-tabs" aria-label="Supply desk">
        <a href="{{ route('staff.procurement.desk', [$counter->branch, 'tab' => 'today']) }}" @if ($tab === 'today') aria-current="page" @endif>Today @if ($notices->count())<span class="sc-badge">{{ $notices->count() }}</span>@endif</a>
        <a href="{{ route('staff.procurement.desk', [$counter->branch, 'tab' => 'demand', 'date' => $iso]) }}" @if ($tab === 'demand') aria-current="page" @endif>Chef demand</a>
        <a href="{{ route('staff.procurement.desk', [$counter->branch, 'tab' => 'orders']) }}" @if ($tab === 'orders') aria-current="page" @endif>Draft orders @if ($drafts->count())<span class="sc-badge">{{ $drafts->count() }}</span>@endif</a>
        <a href="{{ route('staff.procurement.index', $counter->branch) }}">Forecast</a>
        <a href="{{ route('staff.procurement.plan', $counter->branch) }}">Supplier days</a>
    </nav>

    @if ($tab === 'today')
        <section class="sc-panel">
            <h2>What changed</h2>
            @forelse ($notices as $n)
                <p class="sc-note"><strong>{{ $n->by }}</strong>
                    @if ($n->action === 'created') asked for {{ \App\Domain\Procurement\ChefDemand::amount((int) $n->to_milli, $n->base_unit) }} of {{ $n->ingredient }}
                    @elseif ($n->action === 'changed') changed {{ $n->ingredient }} from {{ \App\Domain\Procurement\ChefDemand::amount((int) $n->from_milli, $n->base_unit) }} to {{ \App\Domain\Procurement\ChefDemand::amount((int) $n->to_milli, $n->base_unit) }}
                    @else removed {{ $n->ingredient }} ({{ \App\Domain\Procurement\ChefDemand::amount((int) $n->from_milli, $n->base_unit) }})@endif
                    for {{ \Illuminate\Support\Carbon::parse($n->needed_on)->format('D j M') }}</p>
            @empty
                <p>Nothing new. Chef requests and changes appear here.</p>
            @endforelse
            @if ($notices->count())
                <form method="POST" action="{{ route('staff.procurement.desk.ack', $counter->branch) }}">@csrf<button type="submit" class="secondary">Mark all as read</button></form>
            @endif
            <p><a href="{{ route('staff.procurement.desk', [$counter->branch, 'tab' => 'demand', 'date' => $today ?? $iso]) }}">Open chef demand</a></p>
        </section>
    @elseif ($tab === 'demand')
        <form method="GET" action="{{ route('staff.procurement.desk', $counter->branch) }}" class="sc-datebar"><input type="hidden" name="tab" value="demand">
            <label>Needed on <input type="date" name="date" value="{{ $iso }}"></label><button type="submit">Show</button></form>
        <form method="POST" action="{{ route('staff.procurement.desk.orders', $counter->branch) }}">@csrf
            <input type="hidden" name="date" value="{{ $iso }}">
            <table class="sc-table"><thead><tr><th></th><th>Ingredient</th><th>Chef asked</th><th>In stock</th><th>Forecast says</th><th>Supplier that day</th></tr></thead><tbody>
                @forelse ($rows as $row)
                    @php($i = $row['ingredient'])
                    <tr>
                        <td><input type="checkbox" name="ingredients[]" value="{{ $i->id }}" @checked($row['line']) aria-label="Choose {{ $i->name }}"></td>
                        <td>{{ $i->name }}</td>
                        <td>@if ($row['line'])<strong>{{ \App\Domain\Procurement\ChefDemand::amount((int) $row['line']->quantity_milli, $i->base_unit) }}</strong><small>{{ $row['line']->by }}@if ($row['line']->remarks) · {{ $row['line']->remarks }}@endif</small>@else<small>none</small>@endif</td>
                        <td>{{ \App\Domain\Procurement\ChefDemand::amount($row['on_hand'], $i->base_unit) }}</td>
                        <td>@if ($row['suggested'] > 0){{ \App\Domain\Procurement\ChefDemand::amount($row['suggested'], $i->base_unit) }}@else<small>nothing needed</small>@endif</td>
                        <td>{{ $row['supplier']->supplier ?? 'No supplier set' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No chef demand and no forecast need for this date.</td></tr>
                @endforelse
            </tbody></table>
            @if (count($rows))
                <label>Order from <select name="source"><option value="chef">Chef demand</option><option value="forecast">Forecast</option><option value="both" selected>Both (the larger of the two)</option></select></label>
                <button type="submit">Make draft orders</button>
                <p class="sc-hint">One draft per supplier of that day. Nothing is sent: you check the drafts, change a supplier if needed, then place them.</p>
            @endif
        </form>
    @else
        @forelse ($drafts as $po)
            <section class="sc-panel">
                <h2>{{ $po->number }} <small>for {{ $po->expected_on ? \Illuminate\Support\Carbon::parse($po->expected_on)->format('D j M') : 'no date' }}</small></h2>
                <p>{{ $suppliers->firstWhere('id', $po->supplier_id)->name ?? 'Supplier' }} · <a href="{{ route('staff.procurement.order', [$counter->branch, $po->id]) }}">Open and place order</a></p>
                <table class="sc-table"><thead><tr><th>Ingredient</th><th>Quantity</th><th>Change supplier</th></tr></thead><tbody>
                    @foreach ($draftLines->get($po->id, collect()) as $line)
                        <tr><td>{{ $line->ingredient }}</td><td>{{ \App\Domain\Procurement\ChefDemand::amount((int) $line->ordered_milli, $line->base_unit) }}</td>
                            <td><form method="POST" action="{{ route('staff.procurement.order.supplier', [$counter->branch, $po->id, $line->id]) }}" class="sc-inline">@csrf
                                <select name="supplier_id" aria-label="Supplier">@foreach ($suppliers as $s)@if (in_array($s->id, $listing[$line->ingredient_id] ?? [], true) && $s->id !== $po->supplier_id)<option value="{{ $s->id }}">{{ $s->name }}</option>@endif @endforeach</select>
                                <input name="reason" placeholder="Why?" minlength="3" maxlength="250" required aria-label="Reason"><button type="submit" class="secondary">Change</button></form></td></tr>
                    @endforeach
                </tbody></table>
            </section>
        @empty
            <p>No draft orders. Make them from the Chef demand tab.</p>
        @endforelse
    @endif
@endsection
