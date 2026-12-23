@extends('layout')
@section('title', 'My settings')
@section('content')
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    <p><a href="{{ route('staff.home') }}">Back</a></p>
    @php($mode = auth('staff')->user()->theme === 'dark' ? 'dark' : 'light')
    <section class="appearance">
        <h2>Appearance</h2>
        <p>Only you see this. It does not change the screen of any other staff member or the restaurant's settings, and it follows you to any device you sign in on.</p>
        <div class="theme-switch" role="radiogroup" aria-label="Appearance">
            @foreach (['light' => 'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41', 'dark' => 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z'] as $value => $path)
                <form method="POST" action="{{ route('staff.theme') }}">
                    @csrf
                    <input type="hidden" name="theme" value="{{ $value }}">
                    <button type="submit" role="radio" aria-checked="{{ $mode === $value ? 'true' : 'false' }}" aria-label="{{ ucfirst($value) }} mode" title="{{ ucfirst($value) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $path }}"/></svg></button>
                </form>
            @endforeach
        </div>
    </section>
    @if (auth('staff')->user()->role === 'owner')
        @php($chosen = \App\Support\BrandColors::valid(auth('staff')->user()->restaurant->brand_color))
        <section class="appearance">
            <h2>Brand colour</h2>
            <p>For {{ auth('staff')->user()->restaurant->name }} only. Every branch and every person of this brand sees it, so you can tell your brands apart at a glance.</p>
            <form method="POST" action="{{ route('staff.brand.colour') }}" id="brand-colour-form">
                @csrf
                <div class="colour-grid">
                    @foreach (\App\Support\BrandColors::NAMES as $key => $label)
                        <label><input type="radio" name="color" value="{{ $key }}" @checked($chosen === $key)><span class="bdot bdot-{{ $key }}" aria-hidden="true"></span>{{ $label }}</label>
                    @endforeach
                </div>
                <button type="submit">Save colour</button>
            </form>
        </section>
        @push('head')<script src="{{ asset('brand-colour.js') }}?v={{ @filemtime(public_path('brand-colour.js')) }}" defer></script>@endpush
    @endif
    <h2>Change password</h2>
    <form method="POST" action="{{ route('staff.password.update') }}" autocomplete="off">
        @csrf
        <label>Current password <input type="password" name="current_password" required maxlength="72" autocomplete="current-password"></label>
        <label>New password (at least 6 characters) <input type="password" name="password" required minlength="6" maxlength="72" autocomplete="new-password"></label>
        <label>New password again <input type="password" name="password_confirmation" required minlength="6" maxlength="72" autocomplete="new-password"></label>
        <button type="submit">Change password</button>
    </form>
@endsection
