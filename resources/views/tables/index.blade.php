@extends('layout')
@section('title', 'Tables · '.$counter->branch->name)
@section('content')
    @include('tables.navigation')
    @if ($counter->can('tables.manage'))
        <section aria-labelledby="guest-heading">
            <h2 id="guest-heading">Guest QR ordering</h2>
            <p>{{ $counter->branch->guest_ordering_enabled ? 'On: guests can send requests from table QR codes. Staff must verify at the table before anything is accepted.' : 'Off: table QR codes show "QR not active".' }}</p>
            <form method="POST" action="{{ route('staff.tables.guest', $counter->branch) }}">
                @csrf
                <input type="hidden" name="enabled" value="{{ $counter->branch->guest_ordering_enabled ? 0 : 1 }}">
                <button type="submit">{{ $counter->branch->guest_ordering_enabled ? 'Turn off' : 'Turn on' }}</button>
            </form>
            <p><a href="{{ route('staff.tables.pdf.all', $counter->branch) }}">Print all QR codes (PDF)</a></p>
        </section>
    @endif

    @include('tables.plan')

    <h2>Tables</h2>
    @forelse ($tables as $table)
        @php($visit = $visits->get($table->id))
        <section id="table-{{ $table->id }}">
            <h3>Table {{ $table->code }} @unless ($table->is_active)<small>(inactive)</small>@endunless</h3>
            <p>{{ $types[$table->type][0] }} · seats {{ $table->capacity }}@if ($table->section) · {{ $table->section }}@endif</p>
            @if ($visit)
                <p>Occupied since {{ \Illuminate\Support\Carbon::parse($visit->opened_at)->timezone('Asia/Dhaka')->format('H:i') }}@if ($visit->waiter_id) · Waiter: {{ $waiters->get($visit->waiter_id)?->name ?? 'Unknown' }}@else · No waiter @endif</p>
                @if ($counter->can('tables.order') && ($counter->staff->role !== 'waiter' || (int) $visit->waiter_id === $counter->staff->id))
                    <p><a href="{{ route('staff.pos.counter', ['branch' => $counter->branch, 'table_visit' => $visit->id]) }}">Take an order</a></p>
                @endif
                @if ($bills->has($visit->id) && $counter->staff->role !== 'waiter')
                    <p><a href="{{ route('staff.pos.bill', [$counter->branch, $bills[$visit->id]]) }}">Open bill</a></p>
                @endif
                @if ($counter->staff->role === 'waiter' && ! $visit->waiter_id && $counter->can('tables.order'))
                    <form method="POST" action="{{ route('staff.tables.visit.claim', [$counter->branch, $visit->id]) }}">@csrf<button type="submit">I will serve this table</button></form>
                @endif
                @if ($capture && ! $visit->customer_id && ($counter->staff->role !== 'waiter' || (int) $visit->waiter_id === $counter->staff->id))
                    <details><summary>Add customer (optional)</summary>
                        <form method="POST" action="{{ route('staff.tables.visit.customer', [$counter->branch, $visit->id]) }}">@csrf @include('pos.customer-fields')<button type="submit">Save customer</button></form>
                    </details>
                @elseif ($visit->customer_id)
                    <p>Customer saved.</p>
                @endif
                @if ($counter->can('tables.visits'))
                    <form method="POST" action="{{ route('staff.tables.visit.waiter', [$counter->branch, $visit->id]) }}">
                        @csrf
                        <label>Waiter
                            <select name="waiter_id">
                                <option value="">No waiter</option>
                                @foreach ($waiters as $waiter)
                                    <option value="{{ $waiter->id }}" @selected((int) $visit->waiter_id === $waiter->id)>{{ $waiter->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit">Assign</button>
                    </form>
                    <form method="POST" action="{{ route('staff.tables.visit.close', [$counter->branch, $visit->id]) }}">@csrf<button type="submit">Close table</button></form>
                @endif
            @elseif ($table->is_active && $counter->can('tables.visits'))
                <form method="POST" action="{{ route('staff.tables.visit.open', [$counter->branch, $table->id]) }}">
                    @csrf
                    <label>Guests <input type="number" name="guests" min="1" max="200"></label>
                    <button type="submit">Open table</button>
                </form>
            @endif
            @if ($counter->can('tables.manage'))
                <details>
                    <summary>Edit table, QR code</summary>
                    <form method="POST" action="{{ route('staff.tables.save', $counter->branch) }}">
                        @csrf
                        <input type="hidden" name="id" value="{{ $table->id }}">
                        <label>Code <input name="code" value="{{ $table->code }}" maxlength="20" required></label>
                        <label>Type <select name="type">@foreach ($types as $code => $type)<option value="{{ $code }}" @selected($table->type === $code)>{{ $type[0] }}</option>@endforeach</select></label>
                        <label>Seats <input type="number" name="capacity" min="1" max="50" value="{{ $table->capacity }}" required></label>
                        <label>Shape <select name="shape"><option value="square" @selected($table->shape === 'square')>Square / rectangle</option><option value="round" @selected($table->shape === 'round')>Round</option></select></label>
                        <label>Area <select name="area_id">@foreach ($floors as $each)<optgroup label="{{ $each->name }}">@foreach ($each->areas as $option)<option value="{{ $option->id }}" @selected((int) $table->area_id === $option->id)>{{ $option->name }}</option>@endforeach</optgroup>@endforeach</select></label>
                        <button type="submit">Save</button>
                    </form>
                    <form method="POST" action="{{ route('staff.tables.status', [$counter->branch, $table->id]) }}">
                        @csrf
                        <input type="hidden" name="active" value="{{ $table->is_active ? 0 : 1 }}">
                        <button type="submit">{{ $table->is_active ? 'Deactivate table' : 'Activate table' }}</button>
                    </form>
                    @if ($table->public_token && $table->is_active)
                        <p><a href="{{ route('staff.tables.png', [$counter->branch, $table->id]) }}">QR image</a> · <a href="{{ route('staff.tables.pdf', [$counter->branch, $table->id]) }}">QR PDF</a></p>
                    @else
                        <p>QR code is not active.</p>
                    @endif
                    <form method="POST" action="{{ route('staff.tables.qr', [$counter->branch, $table->id]) }}">
                        @csrf
                        <button type="submit" name="action" value="regenerate">{{ $table->public_token ? 'Make a new QR (old one stops)' : 'Enable QR' }}</button>
                        @if ($table->public_token)<button type="submit" name="action" value="revoke">Revoke QR</button>@endif
                    </form>
                </details>
            @endif
        </section>
    @empty
        <p>No tables yet.</p>
    @endforelse

    @if ($counter->can('tables.manage'))
        <h2>Add a table</h2>
        <form method="POST" action="{{ route('staff.tables.save', $counter->branch) }}">
            @csrf
            <label>Code <input name="code" maxlength="20" required></label>
            <label>Type <select name="type">@foreach ($types as $code => $type)<option value="{{ $code }}">{{ $type[0] }} (usually {{ $type[1] }})</option>@endforeach</select></label>
            <label>Seats <input type="number" name="capacity" min="1" max="50" value="4" required></label>
            <label>Shape <select name="shape"><option value="square">Square / rectangle</option><option value="round">Round</option></select></label>
            <label>Area <select name="area_id">@foreach ($floors as $each)<optgroup label="{{ $each->name }}">@foreach ($each->areas as $option)<option value="{{ $option->id }}" @selected($area && $option->id === $area->id)>{{ $option->name }}</option>@endforeach</optgroup>@endforeach</select></label>
            <button type="submit">Add table</button>
        </form>
    @endif
@endsection
