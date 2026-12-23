@extends('layout')
@section('title', 'Restaurants')
@push('head')<link rel="stylesheet" href="{{ asset('css/central.css') }}?v={{ @filemtime(public_path('css/central.css')) }}">@endpush
@section('content')
    <p class="cn-muted">Each restaurant is one brand. Open one to manage it.</p>
    <form method="GET" action="{{ route('central.restaurants.index') }}" class="cn-search">
        <input type="search" name="q" value="{{ $term }}" placeholder="Search by restaurant name or any sign-in email" maxlength="100">
        @if ($filter !== 'all')<input type="hidden" name="f" value="{{ $filter }}">@endif
        <button type="submit">Search</button>
    </form>
    <div class="cn-chips">
        @foreach (['all' => 'All', 'active' => 'Active', 'pending' => 'Needs approval', 'trial' => 'Trials'] as $key => $label)
            <a @class(['cn-chip', 'on' => $filter === $key]) href="{{ route('central.restaurants.index', array_filter(['f' => $key === 'all' ? null : $key, 'q' => $term ?: null])) }}">{{ $label }}</a>
        @endforeach
    </div>
    <section class="cn-card">
        <table>
            <thead><tr><th>Restaurant</th><th>Type</th><th>Status</th><th>Branches</th><th>Access</th></tr></thead>
            <tbody>
                @forelse ($restaurants as $restaurant)
                    <tr>
                        <td><a class="cn-name" href="{{ route('central.restaurants.show', $restaurant) }}"><span class="bdot bdot-{{ \App\Support\BrandColors::valid($restaurant->brand_color) }}" aria-hidden="true"></span>{{ $restaurant->name }}</a><div class="cn-muted">{{ $restaurant->email }}</div></td>
                        <td><span class="cn-pill {{ $restaurant->tenant_type === 'trial' ? 'blue' : 'grey' }}">{{ ucfirst($restaurant->tenant_type) }}</span></td>
                        <td>@include('central.state', ['restaurant' => $restaurant])</td>
                        <td>{{ $restaurant->branches_count }}</td>
                        <td class="cn-muted">{{ $restaurant->retired_at ? 'Retired' : ($restaurant->access_expires_at ? 'Until '.$restaurant->access_expires_at->format('d M Y') : 'No expiry') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="cn-muted">Nothing matches.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($restaurants->hasPages())
            <nav aria-label="Restaurant pages" class="cn-pages">
                @if ($restaurants->previousPageUrl())<a href="{{ $restaurants->previousPageUrl() }}" rel="prev">Previous page</a>@endif
                @if ($restaurants->nextPageUrl())<a href="{{ $restaurants->nextPageUrl() }}" rel="next">Next page</a>@endif
            </nav>
        @endif
    </section>
    <section class="cn-card">
        <h2>Add restaurant</h2>
        <form method="POST" action="{{ route('central.restaurants.store') }}" class="cn-inline">
            @csrf
            <label>Name <input name="name" required maxlength="255"></label>
            <label>Restaurant email <input type="email" name="email" required maxlength="254"></label>
            <button type="submit">Add restaurant</button>
        </form>
    </section>
@endsection
