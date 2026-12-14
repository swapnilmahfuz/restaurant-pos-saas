@extends('layout')
@section('title', $customer->anonymized_at ? 'Anonymised customer' : ($customer->name ?? 'Customer'))
@section('content')
    @include('crm.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <dl class="cards">
        <div><dt>Visits</dt><dd>{{ $customer->visits }}</dd></div>
        <div><dt>Spent (after refunds)</dt><dd>{{ $m((int) $customer->spent_minor) }}</dd></div>
        <div><dt>Last visit</dt><dd>{{ $customer->last_visit ? \Illuminate\Support\Carbon::parse($customer->last_visit, 'UTC')->setTimezone('Asia/Dhaka')->format('d M Y') : '—' }}</dd></div>
        <div><dt>Offers</dt><dd>{{ $customer->marketing_consent ? 'Agreed' : 'No' }}</dd></div>
    </dl>
    @if ($counter->can('crm.manage') && ! $customer->anonymized_at)
        <section>
            <h2>Details</h2>
            <form method="POST" action="{{ route('staff.crm.update', [$counter->branch, $customer->id]) }}">
                @csrf
                <label>Name <input name="customer_name" value="{{ $customer->name }}" maxlength="80"></label>
                <label>Phone <input name="customer_phone" value="{{ $customer->phone }}" maxlength="25"></label>
                <label class="option"><input type="checkbox" name="marketing_consent" value="1" @checked($customer->marketing_consent)> {{ \App\Domain\Crm\Customers::consentText($counter->staff->restaurant_id) }}</label>
                <button type="submit">Save</button>
            </form>
        </section>
    @else
        <p>{{ $customer->name }} {{ $customer->phone }}</p>
    @endif
    @if ($counter->staff->role === 'owner' && ! $customer->anonymized_at)
        <form method="POST" action="{{ route('staff.crm.anonymize', [$counter->branch, $customer->id]) }}">
            @csrf
            <label class="option"><input type="checkbox" name="confirm" value="1" required> Remove this customer's name and phone for good</label>
            <button type="submit">Anonymise customer</button>
        </form>
    @endif
    <h2>Visits</h2>
    <table>
        <thead><tr><th>Bill</th><th>Branch</th><th>Date</th><th>Amount</th><th></th></tr></thead>
        <tbody>
            @forelse ($bills as $bill)
                <tr><td>#{{ $bill->id }}</td><td>{{ $bill->branch }}</td><td>{{ \Illuminate\Support\Carbon::parse($bill->settled_at, 'UTC')->setTimezone('Asia/Dhaka')->format('d M Y H:i') }}</td><td>{{ $m((int) $bill->settled_total_minor) }}</td><td>{{ $bill->status === 'refunded' ? 'Refunded' : '' }}</td></tr>
            @empty
                <tr><td colspan="5">No paid visits yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    <h2>Consent history</h2>
    <ul>
        @forelse ($consents as $consent)
            <li>{{ \Illuminate\Support\Carbon::parse($consent->created_at, 'UTC')->setTimezone('Asia/Dhaka')->format('d M Y H:i') }} · {{ $consent->consent ? 'Agreed' : 'Withdrawn' }} · {{ $consent->source }}</li>
        @empty
            <li>No consent was ever given.</li>
        @endforelse
    </ul>
@endsection
