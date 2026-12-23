@extends('layout')
@section('title', 'Inbox')
@push('head')<link rel="stylesheet" href="{{ asset('css/central.css') }}?v={{ @filemtime(public_path('css/central.css')) }}">@endpush
@section('content')
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    <p class="cn-muted">Requests that need a person. Finished ones disappear.</p>
    <section class="cn-card">
        <h2>Waiting for approval</h2>
        <table><tbody>
            @foreach ($pendingRestaurants as $row)
                <tr><td><b>{{ $row->name }}</b><div class="cn-muted">New restaurant · {{ $row->email }}</div></td><td class="cn-right"><a class="cn-btn" href="{{ route('central.restaurants.show', $row) }}">Review</a></td></tr>
            @endforeach
            @foreach ($pendingBranches as $row)
                <tr><td><b>{{ $row->restaurant }} · {{ $row->branch }}</b><div class="cn-muted">New branch</div></td><td class="cn-right"><a class="cn-btn" href="{{ route('central.restaurants.show', [$row->restaurant_id, 'tab' => 'branches']) }}">Review</a></td></tr>
            @endforeach
            @if ($pendingRestaurants->isEmpty() && $pendingBranches->isEmpty())
                <tr><td class="cn-muted">Nothing is waiting for approval.</td></tr>
            @endif
        </tbody></table>
    </section>
    <section class="cn-card">
        <h2>Demo requests</h2>
        @if ($requests->isEmpty())
            <p class="cn-muted">No new demo requests.</p>
        @else
            <table>
                <thead><tr><th>When</th><th>Name</th><th>Phone</th><th>Restaurant</th><th></th></tr></thead>
                <tbody>
                @foreach ($requests as $row)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($row->created_at)->format('d M H:i') }}</td>
                        <td>{{ $row->name }}</td>
                        <td><a href="tel:{{ preg_replace('/[^0-9+]/', '', $row->phone) }}">{{ $row->phone }}</a></td>
                        <td>{{ $row->restaurant_name ?: '-' }}</td>
                        <td class="cn-right"><form method="POST" action="{{ route('central.demo-requests.contacted', $row->id) }}">@csrf @method('PATCH')<button type="submit" class="cn-ghost">Mark contacted</button></form></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        <p><a href="{{ route('central.demo-requests') }}">See all, including contacted</a></p>
    </section>
@endsection
