@extends('layout')
@section('title', $central ? 'Central administrator sign-in' : 'Restaurant staff sign-in')
@section('content')
    @if (! $central && empty($company))
        <form method="POST" action="{{ route('staff.login.company') }}">
            @csrf
            <h2>Find your company</h2>
            <label>Restaurant email
                <input type="email" name="restaurant_email" value="{{ is_string(old('restaurant_email')) ? old('restaurant_email') : '' }}" autocomplete="off" required maxlength="254" autofocus>
            </label>
            <button type="submit">Find company</button>
        </form>
    @elseif (! $central && isset($profiles))
        <div class="login-card">
            <span class="company-badge big" aria-hidden="true">{{ mb_strtoupper(mb_substr($company['name'], 0, 1)) }}</span>
            <h2 class="login-title">{{ $company['name'] }}</h2>
            @if ($profile)
                <p class="login-caption">Enter your password</p>
                <div class="profiles one">
                    <span class="profile-choice current"><span aria-hidden="true">{{ \App\Support\Initials::of($profile->name) }}</span><strong>{{ $profile->name }}</strong><small>{{ ucfirst($profile->role) }}</small></span>
                </div>
                <form method="POST" action="{{ route('staff.login.profile') }}" class="profile-form">
                    @csrf
                    <input type="hidden" name="staff" value="{{ $profile->id }}">
                    <label>Password
                        <input type="password" name="password" autocomplete="current-password" required autofocus>
                    </label>
                    <button type="submit">Sign in</button>
                </form>
                <p class="login-links"><a href="{{ route('staff.login') }}">Choose another profile</a></p>
            @else
                <p class="login-caption">Who is signing in?</p>
                <div class="profiles">
                    @forelse ($profiles as $person)
                        <a class="profile-choice" href="{{ route('staff.login', ['profile' => $person->id]) }}">
                            <span aria-hidden="true">{{ \App\Support\Initials::of($person->name) }}</span>
                            <strong>{{ $person->name }}</strong><small>{{ ucfirst($person->role) }}</small>
                        </a>
                    @empty
                        <p>No active staff accounts.</p>
                    @endforelse
                </div>
                <p class="login-links"><a href="{{ route('staff.login', ['email' => 1]) }}">Sign in with staff email instead</a></p>
            @endif
            <form method="POST" action="{{ route('staff.login.change') }}" class="login-links">
                @csrf
                <button type="submit" class="link">Not this restaurant? Change</button>
            </form>
        </div>
    @else
        <form method="POST" action="{{ route($central ? 'central.login' : 'staff.login') }}">
            @csrf
            @unless ($central)
                <div class="company-card">
                    <span class="company-badge" aria-hidden="true">{{ mb_strtoupper(mb_substr($company['name'], 0, 1)) }}</span>
                    <strong>{{ $company['name'] }}</strong>
                    <small>{{ $company['email'] }}</small>
                </div>
                <input type="hidden" name="restaurant_email" value="{{ $company['email'] }}">
            @endunless
            <label>{{ $central ? 'Administrator email' : 'Staff email' }}
                <input type="email" name="email" value="{{ is_string(old('email')) ? old('email') : '' }}" autocomplete="username" required maxlength="254" autofocus>
            </label>
            <label>Password
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <button type="submit">Sign in</button>
        </form>
        @unless ($central)
            <form method="POST" action="{{ route('staff.login.change') }}">
                @csrf
                <button type="submit" class="link">Not this company? Change</button>
            </form>
        @endunless
    @endif
    <p><a href="{{ route($central ? 'staff.login' : 'central.login') }}">
        {{ $central ? 'Restaurant staff sign-in' : 'Central administrator sign-in' }}
    </a></p>
    @unless ($central || auth('central')->check() || auth('staff')->check())
        <p><a href="{{ route('registration.form') }}">Request restaurant registration</a></p>
        <form method="POST" action="{{ route('demo.start') }}">
            @csrf
            <button type="submit">Open sample demo</button>
        </form>
    @endunless
@endsection
