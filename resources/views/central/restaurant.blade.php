@extends('layout')
@section('title', $restaurant->name)
@push('head')<link rel="stylesheet" href="{{ asset('css/central.css') }}?v={{ @filemtime(public_path('css/central.css')) }}">@endpush
@section('content')
    @php($live = ! $restaurant->retired_at && $restaurant->approval_status === 'approved')
    <p class="cn-crumb"><a href="{{ route('central.restaurants.index') }}">Restaurants</a> › {{ $restaurant->name }}</p>
    <div class="cn-title">
        <span class="bdot bdot-{{ \App\Support\BrandColors::valid($restaurant->brand_color) }} cn-big" aria-hidden="true"></span>
        @include('central.state', ['restaurant' => $restaurant])
        <span class="cn-pill {{ $restaurant->tenant_type === 'trial' ? 'blue' : 'grey' }}">{{ ucfirst($restaurant->tenant_type) }}</span>
    </div>
    <p class="cn-muted">Restaurant email <strong>{{ $restaurant->email }}</strong></p>
    <nav class="cn-tabs" aria-label="Restaurant sections">
        @foreach (['overview' => 'Overview', 'branches' => 'Branches ('.$branches->count().')', 'people' => 'People ('.$staff->count().')', 'licences' => 'Licences', 'activity' => 'Activity'] as $key => $label)
            <a @class(['on' => $tab === $key]) href="{{ route('central.restaurants.show', [$restaurant, 'tab' => $key === 'overview' ? null : $key]) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($tab === 'overview')
        @if ($restaurant->retired_at)
            <p class="cn-card">This tenant is retired. Its records are retained.</p>
        @elseif ($restaurant->approval_status === 'pending')
            <div class="cn-card cn-warnbox"><h2>This restaurant is waiting for approval</h2><p class="cn-muted">Check the details, then approve. Nothing works for them until you do.</p>
                @include('central.approval', ['action' => route('central.restaurants.approval', $restaurant)])</div>
        @elseif ($restaurant->approval_status === 'approved')
            <div class="cn-card"><h2>Status</h2><p>{{ $restaurant->is_active ? 'Active' : 'Inactive' }}</p>
                @include('central.status', ['action' => route('central.restaurants.status', $restaurant), 'isActive' => $restaurant->is_active, 'label' => 'restaurant'])</div>
        <div class="cn-card">
        @unless ($restaurant->tenant_type === 'demo')
            <form method="POST" action="{{ route('central.restaurants.landing', $restaurant) }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="show" value="{{ $restaurant->show_on_landing ? 0 : 1 }}">
                <p>Public client list: <strong>{{ $restaurant->show_on_landing ? 'Shown' : 'Not shown' }}</strong> <small>(only with the restaurant's permission)</small></p>
                <button type="submit">{{ $restaurant->show_on_landing ? 'Remove from client list' : 'Show in client list' }}</button>
            </form>
            <form method="POST" action="{{ route('central.restaurants.connection-cap', $restaurant) }}">
                @csrf
                @method('PATCH')
                <label>Monthly limit for paid connections (all enabled ones together)
                    <input name="cap" value="{{ $restaurant->paid_connection_cap_minor === null ? '' : \App\Domain\Pos\Money::display($restaurant->paid_connection_cap_minor) }}" inputmode="decimal">
                </label>
                <p><small>Blank means no paid connection may be enabled.</small></p>
                <button type="submit">Save limit</button>
            </form>
            <form method="POST" action="{{ route('central.restaurants.expiration', $restaurant) }}">
                @csrf
                @method('PATCH')
                <label>Access days from today
                    <input type="number" name="access_days" min="1" max="366" @required($restaurant->tenant_type === 'trial')>
                </label>
                @if ($restaurant->tenant_type === 'trial')
                    <label>Keep trial data for days after it ends
                        <input type="number" name="retention_days" min="0" max="365" value="{{ $restaurant->trial_retention_days }}">
                    </label>
                @endif
                @if ($restaurant->access_expires_at)
                    <p>Current expiry: {{ $restaurant->access_expires_at->toIso8601String() }}</p>
                @endif
                @if ($restaurant->tenant_type === 'production')
                    <p>Leave blank to remove the expiry.</p>
                @endif
                <button type="submit">Save access expiry</button>
            </form>
        @endunless
        </div>
        @endif
    @if ($restaurant->tenant_type === 'trial' && ! $restaurant->retired_at)
        <section>
            <h2>Replace trial</h2>
            <p>Both actions retire this trial and require a new restaurant email. Conversion creates a production tenant with no sample records or licenses.</p>
            <details>
                <summary>Reset trial</summary>
                <form method="POST" action="{{ route('central.restaurants.replacement', $restaurant) }}">
                    @csrf
                    <input type="hidden" name="action" value="reset">
                    @include('forms.restaurant-owner')
                    @include('central.trial-settings')
                    <button type="submit">Retire and reset trial</button>
                </form>
            </details>
            <details>
                <summary>Convert to production</summary>
                <form method="POST" action="{{ route('central.restaurants.replacement', $restaurant) }}">
                    @csrf
                    <input type="hidden" name="action" value="convert">
                    @include('forms.restaurant-owner')
                    <button type="submit">Retire trial and open production tenant</button>
                </form>
            </details>
        </section>
    @endif
    @endif

    @if ($tab === 'branches')
    <section>
        <h2>Branches</h2>
        @forelse ($branches as $branch)
            <div class="record" id="branch-{{ $branch->id }}">
                <strong>{{ $branch->name }}</strong>
                <span>{{ ucfirst($branch->approval_status) }} · {{ $branch->is_active ? 'Active' : 'Inactive' }}</span>
                @if (! $restaurant->retired_at && $restaurant->approval_status === 'approved')
                    @if ($branch->approval_status === 'pending')
                        @include('central.approval', ['action' => route('central.restaurants.branches.approval', [$restaurant, $branch])])
                    @elseif ($branch->approval_status === 'approved')
                        @include('central.status', [
                            'action' => route('central.restaurants.branches.status', [$restaurant, $branch]),
                            'isActive' => $branch->is_active,
                            'label' => 'branch',
                        ])
                        <form method="POST" action="{{ route('central.restaurants.branches.marketplace', [$restaurant, $branch]) }}">
                            @csrf @method('PATCH')
                            <input type="hidden" name="blocked" value="{{ $branch->marketplace_blocked ? 0 : 1 }}">
                            <button type="submit">{{ $branch->marketplace_blocked ? 'Allow in marketplace' : 'Block from marketplace' }}</button>
                            <small>{{ $branch->marketplace_listed ? 'Owner chose to be listed.' : 'Owner has not chosen to be listed.' }}</small>
                        </form>
                        <details open>
                            <summary>Branch licenses</summary>
                            @include('central.license-form', [
                                'action' => route('central.restaurants.branches.licenses.bulk', [$restaurant, $branch]), 'scope' => 'branch-'.$branch->id,
                                'granted' => ($branchGrants->get($branch->id) ?? collect())->mapWithKeys(fn ($g) => [$g->erp_module_id => (bool) $g->is_enabled]),
                            ])
                        </details>
                    @endif
                @endif
            </div>
        @empty
            <p>No branches yet.</p>
        @endforelse

        @if (! $restaurant->retired_at && $restaurant->approval_status === 'approved' && $restaurant->tenant_type !== 'demo')
        <h3>Add and approve branch</h3>
        <form method="POST" action="{{ route('central.restaurants.branches.store', $restaurant) }}">
            @csrf
            <label>Name <input name="name" required maxlength="255"></label>
            <button type="submit">Add and approve branch</button>
        </form>
        @endif
    </section>
    @endif

    @if ($tab === 'people')
    <section>
        <h2>Staff</h2>
        @forelse ($staff as $member)
            <article class="record">
                <h3>{{ $member->name }}</h3>
                <p>{{ $member->email }} · {{ \App\Domain\Commercial\ModuleCatalog::roleLabel($member->role) }} · {{ $member->is_active ? 'Active' : 'Inactive' }}</p>
                @if (! $restaurant->retired_at && $restaurant->approval_status === 'approved' && $restaurant->tenant_type !== 'demo')
                <form method="POST" action="{{ route('central.restaurants.staff.role', [$restaurant, $member]) }}">
                    @csrf
                    @method('PATCH')
                    @include('central.role-options', ['selectedRole' => $member->role])
                    <button type="submit">Save role</button>
                </form>
                @include('central.status', [
                    'action' => route('central.restaurants.staff.status', [$restaurant, $member]),
                    'isActive' => $member->is_active,
                    'label' => 'staff account',
                ])
                <form method="POST" action="{{ route('central.restaurants.staff.branches', [$restaurant, $member]) }}">
                    @csrf
                    @method('PUT')
                    @include('central.branch-options', ['selected' => $member->branches->modelKeys()])
                    <button type="submit">Save branch access</button>
                </form>
                @endif
            </article>
        @empty
            <p>No staff accounts yet.</p>
        @endforelse

        @if (! $restaurant->retired_at && $restaurant->approval_status === 'approved' && $restaurant->tenant_type !== 'demo')
        <h3>Add staff account</h3>
        <form method="POST" action="{{ route('central.restaurants.staff.store', $restaurant) }}">
            @csrf
            <label>Name <input name="name" required maxlength="255"></label>
            <label>Staff email <input type="email" name="email" required maxlength="254"></label>
            @include('central.role-options', ['selectedRole' => 'cashier'])
            <label>Initial password
                <input type="password" name="password" autocomplete="new-password" minlength="6" required>
                <small>Use at least 6 characters and at most 72 bytes.</small>
            </label>
            @include('central.branch-options', ['selected' => []])
            <button type="submit">Add staff account</button>
        </form>
        @endif
    </section>
    @endif

    @if ($tab === 'licences')
        @if ($live)
        <section id="licenses">
            <h2>Licences for {{ $restaurant->name }}</h2>
            <p class="cn-muted">What the whole restaurant may use. Each branch can then be given any of these.</p>
            @include('central.license-form', [
                'action' => route('central.restaurants.licenses.bulk', $restaurant), 'scope' => 'restaurant',
                'granted' => $restaurantGrants->map(fn ($v) => (bool) $v),
            ])
        </section>
        @else
            <p class="cn-card cn-muted">Licences can be set once the restaurant is approved.</p>
        @endif
    @endif

    @if ($tab === 'activity')
    <section>
        <h2>Recent commercial audit events</h2>
        <ul>
            @forelse ($audit as $event)
                <li>{{ $event->created_at }} · {{ $event->event }} · {{ $event->actor_type }} {{ $event->actor_id }}@if ($event->branch_id) · branch {{ $event->branch_id }}@endif <code>{{ $event->details }}</code></li>
            @empty
                <li>No commercial events recorded.</li>
            @endforelse
        </ul>
    </section>
    @endif
@endsection
@push('scripts')<script src="{{ asset('licenses.js') }}?v={{ @filemtime(public_path('licenses.js')) }}"></script>@endpush
