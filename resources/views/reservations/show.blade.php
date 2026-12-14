@extends('layout')
@section('title', 'Reservation · '.$reservation->name)
@section('content')
    @include('reservations.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($date = substr($reservation->starts_at, 0, 10))
    @php($live = in_array($reservation->status, ['pending', 'confirmed', 'arrived'], true))
    <p><a href="{{ route('staff.reservations.index', [$counter->branch, 'date' => $date]) }}">Back to {{ $date }}</a></p>
    <h2>{{ $reservation->name }} <small>{{ $statuses[$reservation->status] }}</small></h2>
    <p>{{ $date }} {{ substr($reservation->starts_at, 11, 5) }}–{{ substr($reservation->ends_at, 11, 5) }} · Table {{ $table?->code }} · party of {{ $reservation->party_size }}@if ($reservation->phone) · {{ $reservation->phone }}@endif</p>
    @if ($reservation->notes)<p>{{ $reservation->notes }}</p>@endif
    @if ($reservation->status_reason)<p>Reason: {{ $reservation->status_reason }}</p>@endif
    @if ($bill)<p><a href="{{ route('staff.pos.bill', [$counter->branch, $bill]) }}">Open the bill</a></p>@endif

    @if ($counter->can('reservations.manage'))
        @if ($live)
            <section>
                <h3>Next step</h3>
                @if ($reservation->status === 'pending')
                    <form method="POST" action="{{ route('staff.reservations.move', [$counter->branch, $reservation->id, 'confirm']) }}">@csrf<button type="submit">Confirm</button></form>
                @endif
                @if (in_array($reservation->status, ['pending', 'confirmed'], true))
                    <form method="POST" action="{{ route('staff.reservations.move', [$counter->branch, $reservation->id, 'arrive']) }}">@csrf<button type="submit">Guests arrived</button></form>
                @endif
                @if ($reservation->status === 'arrived' && $counter->can('tables.visits'))
                    <form method="POST" action="{{ route('staff.reservations.seat', [$counter->branch, $reservation->id]) }}">@csrf<button type="submit">Seat guests and open the table visit</button></form>
                @endif
                @foreach (['cancel' => 'Cancel reservation', 'no_show' => 'Mark as no-show'] as $action => $label)
                    @continue($action === 'no_show' && $reservation->status === 'arrived')
                    <form method="POST" action="{{ route('staff.reservations.move', [$counter->branch, $reservation->id, $action]) }}">
                        @csrf
                        <label>Reason <input name="reason" maxlength="250" required></label>
                        <button type="submit">{{ $label }}</button>
                    </form>
                @endforeach
            </section>
            <section>
                <h3>Change reservation</h3>
                <form method="POST" action="{{ route('staff.reservations.update', [$counter->branch, $reservation->id]) }}">
                    @csrf
                    @include('reservations.form')
                    <button type="submit">Save changes</button>
                </form>
            </section>
        @endif
    @endif

    <section>
        <h3>Advance</h3>
        @if ($advance)
            @php($left = $advance->amount_minor - $advance->applied_minor - $advance->refunded_minor - $advance->forfeited_minor)
            <p>Received {{ $m((int) $advance->amount_minor) }} by {{ $methods[$advance->method] }}@if ($advance->reference) · {{ $advance->reference }}@endif.
                Used on the bill {{ $m((int) $advance->applied_minor) }} · Refunded {{ $m((int) $advance->refunded_minor) }} · Kept {{ $m((int) $advance->forfeited_minor) }} · <strong>Still held {{ $m((int) $left) }}</strong></p>
            <p><small>An advance is guest money, not a sale. It becomes a sale only when it is used against the bill.</small></p>
            @if ($left > 0 && $counter->can('reservations.refund'))
                <form method="POST" action="{{ route('staff.reservations.release', [$counter->branch, $reservation->id, 'refund']) }}">
                    @csrf
                    <label>Amount <input name="amount" value="{{ $m((int) $left) }}" inputmode="decimal" required></label>
                    <label>Reason <input name="reason" maxlength="250" required></label>
                    <label>Reference (non-cash) <input name="reference" maxlength="120" autocomplete="off"></label>
                    <label class="option"><input type="checkbox" name="confirmed" value="1" required> I returned this money to the guest</label>
                    <button type="submit">Refund advance</button>
                </form>
                @unless ($live || $reservation->status === 'seated')
                    <form method="POST" action="{{ route('staff.reservations.release', [$counter->branch, $reservation->id, 'keep']) }}">
                        @csrf
                        <label>Amount <input name="amount" value="{{ $m((int) $left) }}" inputmode="decimal" required></label>
                        <label>Reason <input name="reason" maxlength="250" required></label>
                        <label class="option"><input type="checkbox" name="confirmed" value="1" required> The owner agreed that the restaurant keeps this amount</label>
                        <button type="submit">Keep advance</button>
                    </form>
                @endunless
            @endif
            <h4>History</h4>
            <ul>
                @foreach ($events as $event)
                    <li>{{ $event->created_at }} · {{ ucfirst($event->event) }} {{ $m((int) $event->amount_minor) }} · {{ $event->staff_name }}@if ($event->reason) · {{ $event->reason }}@endif</li>
                @endforeach
            </ul>
        @elseif ($counter->can('reservations.advance') && in_array($reservation->status, ['pending', 'confirmed', 'arrived', 'seated'], true))
            <form method="POST" action="{{ route('staff.reservations.advance', [$counter->branch, $reservation->id]) }}">
                @csrf
                <label>Amount <input name="amount" inputmode="decimal" required></label>
                <label>Method
                    <select name="method">
                        @foreach ($counter->methods() as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach
                    </select>
                </label>
                <label>Reference (non-cash) <input name="reference" maxlength="120" autocomplete="off"></label>
                <label class="option"><input type="checkbox" name="confirmed" value="1" required> I received this money</label>
                <button type="submit">Record advance</button>
            </form>
        @else
            <p>No advance.</p>
        @endif
    </section>
@endsection
