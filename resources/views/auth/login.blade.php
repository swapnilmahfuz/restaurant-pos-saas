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
