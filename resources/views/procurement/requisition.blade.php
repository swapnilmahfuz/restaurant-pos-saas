@extends('layout')
@section('title', 'Requisition '.$requisition->id)
@section('content')
    @include('procurement.nav')
    <h2>Requisition {{ $requisition->id }} <small>{{ ucfirst($requisition->status) }}</small></h2>
    @if ($requisition->note)<p>{{ $requisition->note }}</p>@endif @if ($requisition->decision_note)<p>Decision: {{ $requisition->decision_note }}</p>@endif
    <ul>
        @foreach ($lines as $line)
            <li>{{ $line->ingredient }} · {{ \App\Domain\Inventory\Units::show((int) $line->quantity_milli, $line->base_unit) }} · {{ $line->supplier ?? 'preferred supplier' }}
                @if ($requisition->status === 'draft' && $counter->can('procurement.request'))
                    <form method="POST" action="{{ route('staff.procurement.lines.remove', [$counter->branch, $requisition->id, $line->id]) }}">@csrf<button type="submit">Remove</button></form>
                @endif</li>
        @endforeach
    </ul>
    @if ($requisition->status === 'draft' && $counter->can('procurement.request'))
        <form method="POST" action="{{ route('staff.procurement.lines.add', [$counter->branch, $requisition->id]) }}">@csrf
            <label>Ingredient <select name="ingredient_id">@foreach ($ingredients as $i)<option value="{{ $i->id }}">{{ $i->name }}</option>@endforeach</select></label>
            <input name="quantity" inputmode="decimal" required aria-label="Quantity"><select name="unit" aria-label="Unit">@foreach (array_keys($units) as $code)<option>{{ $code }}</option>@endforeach</select>
            <label>Supplier <select name="supplier_id"><option value="">Preferred</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></label>
            <button type="submit">Add line</button>
        </form>
        <form method="POST" action="{{ route('staff.procurement.requisition.step', [$counter->branch, $requisition->id, 'submit']) }}">@csrf<button type="submit">Submit for approval</button></form>
    @endif
    @if ($requisition->status === 'submitted' && $counter->can('procurement.approve'))
        <form method="POST" action="{{ route('staff.procurement.requisition.step', [$counter->branch, $requisition->id, 'approve']) }}">@csrf<button type="submit">Approve and create purchase order drafts</button></form>
        <form method="POST" action="{{ route('staff.procurement.requisition.step', [$counter->branch, $requisition->id, 'reject']) }}">@csrf<label>Reason <input name="note" maxlength="250" required></label><button type="submit">Reject</button></form>
    @endif
    @foreach ($orders as $o)<p><a href="{{ route('staff.procurement.order', [$counter->branch, $o->id]) }}">{{ $o->number }}</a> · {{ ucfirst($o->status) }}</p>@endforeach
@endsection
