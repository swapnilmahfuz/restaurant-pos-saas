@extends('layout')
@section('title', 'Customers')
@section('content')
    @include('crm.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @if ($counter->staff->role === 'owner')
        <form method="POST" action="{{ route('staff.crm.consent-text', $counter->branch) }}">
            @csrf
            <label>Consent wording shown to customers (one consent, written by you)
                <textarea name="consent_text" maxlength="300" rows="2" placeholder="{{ \App\Domain\Crm\Customers::DEFAULT_CONSENT }}">{{ \App\Models\Restaurant::query()->whereKey($counter->staff->restaurant_id)->value('customer_consent_text') }}</textarea>
            </label>
            <p><small>Customers with no visit for two years are anonymised automatically.</small></p>
            <button type="submit">Save wording</button>
        </form>
    @endif
    <form method="GET" class="filters">
        <label>Search name or phone <input name="q" value="{{ $q }}" maxlength="80"></label>
        <label class="option"><input type="checkbox" name="consent" value="1" @checked($consentOnly)> Agreed to offers only</label>
        <button type="submit">Search</button>
    </form>
    <table>
        <thead><tr><th>Customer</th><th>Phone</th><th>Visits</th><th>Spent</th><th>Last visit</th><th>Offers</th></tr></thead>
        <tbody>
            @forelse ($list as $customer)
                <tr>
                    <td><a href="{{ route('staff.crm.show', [$counter->branch, $customer->id]) }}">{{ $customer->anonymized_at ? 'Anonymised' : ($customer->name ?? 'No name') }}</a></td>
                    <td>{{ $customer->phone }}</td><td>{{ $customer->visits }}</td><td>{{ $m((int) $customer->spent_minor) }}</td>
                    <td>{{ $customer->last_visit ? \Illuminate\Support\Carbon::parse($customer->last_visit, 'UTC')->setTimezone('Asia/Dhaka')->format('d M Y') : '—' }}</td>
                    <td>{{ $customer->marketing_consent ? 'Yes' : 'No' }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No customers found.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('pos.pages', ['pages' => $list])
    @if ($counter->can('crm.export'))
        <p><a href="{{ route('staff.crm.export', [$counter->branch, 'consent' => $consentOnly ? 1 : null]) }}">Download this list (.xlsx)</a> — contains phone numbers. Use only for what customers agreed to.</p>
    @endif
@endsection
