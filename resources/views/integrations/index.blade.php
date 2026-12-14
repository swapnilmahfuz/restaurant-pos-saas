@extends('layout')
@section('title', 'Connections')
@section('content')
    @include('integrations.nav')
    <p>Connections to outside services start switched off. Nothing here contacts a provider yet; it only prepares safe, signed endpoints and records approvals.</p>
    @php($cap = \App\Domain\Integrations\Registry::cap($counter))
    <p>Platform limit for paid connections: @if ($cap['cap'] === null) none set, so no paid connection can be enabled @else {{ \App\Domain\Pos\Money::display($cap['cap']) }} a month ({{ \App\Domain\Pos\Money::display($cap['used']) }} used) @endif. Only the platform administrator changes it.</p>
    <table><thead><tr><th>Name</th><th>Kind</th><th>Provider</th><th>Status</th><th>Cost</th></tr></thead><tbody>
        @forelse ($rows as $r)
            <tr><td><a href="{{ route('staff.integrations.show', [$counter->branch, $r->id]) }}">{{ $r->label }}</a></td><td>{{ $kinds[$r->kind] }}</td><td>{{ $r->provider }}</td><td>{{ ucfirst($r->status) }}</td>
                <td>@if ($r->is_paid){{ \App\Domain\Pos\Money::display((int) $r->monthly_cost_minor) }} a month · {{ $r->cost_approved_at ? 'approved' : 'not approved' }}@else Free @endif</td></tr>
        @empty
            <tr><td colspan="5">No connections yet.</td></tr>
        @endforelse
    </tbody></table>
    <form method="POST" action="{{ route('staff.integrations.store', $counter->branch) }}">@csrf
        <label>Kind <select name="kind">@foreach ($kinds as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
        <label>Provider name <input name="provider" maxlength="60" required></label>
        <label>Label <input name="label" maxlength="80" required></label>
        <label>Branch <select name="branch_id"><option value="">Whole restaurant</option>@foreach ($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></label>
        <button type="submit">Add connection</button>
    </form>
@endsection
