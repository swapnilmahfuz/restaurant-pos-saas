<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Restaurant POS</title>
    <link rel="stylesheet" href="{{ asset('app.css') }}">
    @stack('head')
</head>
<body>
    <header>
        <a class="brand" href="{{ auth('central')->check() ? route('central.home') : route('staff.home', ['workspace' => 1]) }}">Restaurant POS</a>
        <nav aria-label="Main navigation">
            @if (auth('staff')->check() || auth('central')->check())
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit">Sign out</button>
                </form>
            @endif
        </nav>
    </header>
    <main @class(['wide-workspace' => request()->routeIs('staff.pos.counter')])>
        <h1>@yield('title')</h1>
        @if ($errors->any())
            <ul class="errors" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @yield('content')
    </main>
    @stack('scripts')
</body>
</html>
