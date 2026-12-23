@extends('layout')
@section('title', 'Overview')
@push('head')<link rel="stylesheet" href="{{ asset('css/central.css') }}?v={{ @filemtime(public_path('css/central.css')) }}">@endpush
@section('content')
    <p class="cn-muted">What needs you today, and how the platform is doing.</p>
    @php($attention = $pendingRestaurants->count() + $pendingBranches->count() + $endingTrials->count() + ($newRequests > 0 ? 1 : 0))
    <section class="cn-card">
        <h2>Needs your attention</h2>
        @foreach ($pendingRestaurants as $row)
            <div class="cn-attn"><b>{{ $row->name }}: new restaurant waiting for approval</b><a class="cn-btn" href="{{ route('central.restaurants.show', $row) }}">Review</a></div>
        @endforeach
        @foreach ($pendingBranches as $row)
            <div class="cn-attn"><b>{{ $row->restaurant }}: branch "{{ $row->branch }}" waiting for approval</b><a class="cn-btn" href="{{ route('central.restaurants.show', [$row->restaurant_id, 'tab' => 'branches']) }}">Review</a></div>
        @endforeach
        @if ($newRequests > 0)
            <div class="cn-attn"><b>{{ $newRequests }} new demo {{ $newRequests === 1 ? 'request' : 'requests' }}, nobody has called yet</b><a class="cn-btn" href="{{ route('central.inbox') }}">Open inbox</a></div>
        @endif
        @foreach ($endingTrials as $row)
            <div class="cn-attn cn-attn-red"><b>{{ $row->name }}: trial ends {{ $row->access_expires_at->isPast() ? 'already' : 'in '.max(0, (int) ceil(now()->diffInDays($row->access_expires_at, false))).' days' }}</b><a class="cn-btn cn-ghost" href="{{ route('central.restaurants.show', $row) }}">Convert or extend</a></div>
        @endforeach
        @if ($attention === 0)
            <p class="cn-muted">Nothing is waiting. Well done.</p>
        @endif
    </section>
    <div class="cn-grid4">
        <div class="cn-card"><div class="cn-muted">Restaurants (brands)</div><div class="cn-k">{{ $counts['restaurants'] }}</div></div>
        <div class="cn-card"><div class="cn-muted">Branches</div><div class="cn-k">{{ $counts['branches'] }}</div></div>
        <div class="cn-card"><div class="cn-muted">Trials</div><div class="cn-k">{{ $counts['trials'] }}</div></div>
        <div class="cn-card"><div class="cn-muted">Access ending in 30 days</div><div class="cn-k">{{ $counts['expiring'] }}</div></div>
    </div>
    <section class="cn-card">
        <h2>Recent activity</h2>
        <ul class="cn-list">
            @forelse ($activity as $event)
                <li>{{ \Illuminate\Support\Carbon::parse($event->created_at)->format('d M H:i') }} · {{ $event->restaurant ?? 'Platform' }} · {{ str_replace(['.', '_'], ' ', $event->event) }}</li>
            @empty
                <li>Nothing recorded yet.</li>
            @endforelse
        </ul>
    </section>
@endsection
