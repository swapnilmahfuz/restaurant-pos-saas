@extends('layout')
@section('title', $order->number)
@section('content')
    @include('procurement.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <h2>{{ $order->number }} <small>{{ ucfirst($order->status) }}</small></h2>
    <p>{{ $supplier->name }} · expected {{ $order->expected_on ?? 'when placed' }}@if ($order->note) · {{ $order->note }}@endif</p>
    <form method="POST" action="{{ route('staff.procurement.order.receive', [$counter->branch, $order->id]) }}">@csrf
        <input type="hidden" name="key" value="{{ Str::uuid() }}">
        <table><thead><tr><th>Ingredient</th><th>Ordered</th><th>Received</th><th>Price</th>@if (in_array($order->status, ['ordered', 'partial'], true) && $counter->can('procurement.receive'))<th>Arrived now</th>@endif</tr></thead><tbody>
            @foreach ($lines as $line)
                <tr><td>{{ $line->ingredient }}</td><td>{{ \App\Domain\Inventory\Units::show((int) $line->ordered_milli, $line->base_unit) }}</td><td>{{ \App\Domain\Inventory\Units::show((int) $line->received_milli, $line->base_unit) }}</td>
                    <td>{{ $m((int) $line->price_minor) }} per {{ \App\Domain\Inventory\Units::per($line->base_unit) }}</td>
                    @if (in_array($order->status, ['ordered', 'partial'], true) && $counter->can('procurement.receive'))
                        <td><input name="lines[{{ $line->id }}][quantity]" inputmode="decimal" aria-label="Arrived {{ $line->ingredient }}"><select name="lines[{{ $line->id }}][unit]" aria-label="Unit">@foreach (array_keys(array_filter($units, fn ($u) => $u[0] === $line->base_unit)) as $code)<option>{{ $code }}</option>@endforeach</select></td>
                    @endif</tr>
            @endforeach
        </tbody></table>
        @if (in_array($order->status, ['ordered', 'partial'], true) && $counter->can('procurement.receive'))
            <label>Invoice number <input name="invoice" maxlength="120"></label><button type="submit">Receive goods</button>
        @endif
    </form>
    @if ($order->status === 'draft' && ($counter->can('procurement.place') || $counter->can('procurement.approve')))
        <form method="POST" action="{{ route('staff.procurement.order.step', [$counter->branch, $order->id, 'place']) }}">@csrf<button type="submit">Place order with supplier</button></form>
    @endif
    @if (in_array($order->status, ['draft', 'ordered'], true) && ($counter->can('procurement.place') || $counter->can('procurement.approve')))
        <form method="POST" action="{{ route('staff.procurement.order.step', [$counter->branch, $order->id, 'cancel']) }}">@csrf<label>Reason <input name="reason" maxlength="250" required></label><button type="submit">Cancel order</button></form>
    @endif
    <h3>Receipts and payables</h3>
    @forelse ($receipts as $r)
        <p>Receipt {{ $r->id }} · {{ $m((int) $r->total_minor) }} · paid {{ $m((int) $r->paid_minor) }} · owed {{ $m((int) $r->total_minor - (int) $r->paid_minor) }} @if ($r->invoice_ref) · {{ $r->invoice_ref }}@endif</p>
        @if ($r->total_minor > $r->paid_minor && $counter->can('procurement.pay'))
            <form method="POST" action="{{ route('staff.procurement.order.pay', [$counter->branch, $order->id, $r->id]) }}">@csrf
                <input type="hidden" name="key" value="{{ Str::uuid() }}">
                <label>Amount <input name="amount" value="{{ $m((int) $r->total_minor - (int) $r->paid_minor) }}" inputmode="decimal" required></label>
                <select name="method" aria-label="Method">@foreach ($counter->methods() as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach</select>
                <label>Reference <input name="reference" maxlength="120"></label><button type="submit">Record payment</button>
            </form>
        @endif
    @empty
        <p>Nothing received yet.</p>
    @endforelse
@endsection
