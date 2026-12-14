@extends('layout')
@section('title', $row->label)
@section('content')
    @include('integrations.nav')
    @php($b = [$counter->branch, $row->id])
    <h2>{{ $row->label }} <small>{{ $kinds[$row->kind] }} · {{ $row->provider }} · {{ ucfirst($row->status) }}</small></h2>
    <p>Inbound address (POST): <code>{{ url('/hooks/'.$row->public_id) }}</code>. Send headers <code>X-Timestamp</code> (Unix seconds), <code>X-Event-Id</code> (unique) and <code>X-Signature</code> = HMAC-SHA256 of <code>timestamp.eventId.body</code> with the secret. Events older than 5 minutes or repeated are refused.</p>
    <form method="POST" action="{{ route('staff.integrations.cost', $b) }}">@csrf
        <label>Paid service <select name="is_paid"><option value="0" @selected(! $row->is_paid)>No, free</option><option value="1" @selected($row->is_paid)>Yes, paid</option></select></label>
        <label>Monthly cost <input name="monthly_cost" inputmode="decimal" value="{{ $row->monthly_cost_minor !== null ? \App\Domain\Pos\Money::display((int) $row->monthly_cost_minor) : '' }}"></label>
        <button type="submit">Save cost</button>
    </form>
    @if ($row->is_paid && ! $row->cost_approved_at)
        <form method="POST" action="{{ route('staff.integrations.approve', $b) }}">@csrf<button type="submit">Approve this monthly cost</button></form>
    @endif
    @if ($row->status === 'enabled')
        <form method="POST" action="{{ route('staff.integrations.toggle', [...$b, 'disable']) }}">@csrf<button type="submit">Switch off</button></form>
    @else
        <form method="POST" action="{{ route('staff.integrations.toggle', [...$b, 'enable']) }}">@csrf<button type="submit">Switch on</button></form>
    @endif
    <form method="POST" action="{{ route('staff.integrations.rotate', $b) }}">@csrf<button type="submit">Replace secret</button></form>
    <h3>Recent events</h3>
    <table><thead><tr><th>Time</th><th>Result</th><th>Event</th><th>Note</th></tr></thead><tbody>
        @forelse ($events as $e)<tr><td>{{ $e->received_at }}</td><td>{{ ucfirst($e->outcome) }}</td><td>{{ $e->event_id }}</td><td>{{ $e->reason }}</td></tr>@empty<tr><td colspan="4">None yet.</td></tr>@endforelse
    </tbody></table>
@endsection
