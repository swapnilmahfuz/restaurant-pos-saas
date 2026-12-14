<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Restaurant POS</title>
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ @filemtime(public_path('app.css')) }}">
    @stack('head')
</head>
@php($nav = \App\Support\Sidebar::build(request()))
<body @class(['has-sidebar' => ! empty($nav)])>
    @if (! empty($nav))
    <aside class="sidebar" aria-label="Workspace">
        <a class="side-brand" href="{{ auth('central')->check() ? route('central.home') : route('staff.home') }}">
            <span class="logo" aria-hidden="true">{{ mb_strtoupper(mb_substr($nav['title'], 0, 1)) }}</span>
            <span><strong>{{ $nav['title'] }}</strong><small>{{ $nav['subtitle'] }}</small></span>
        </a>
        <nav aria-label="Main navigation">
            @foreach ($nav['groups'] as $group)
                <p class="side-heading">{{ $group['heading'] }}</p>
                <ul class="side-links">
                    @foreach ($group['items'] as $item)
                        <li><a href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif><span class="chip" aria-hidden="true">{{ $item['initial'] }}</span>{{ $item['label'] }}</a></li>
                    @endforeach
                </ul>
            @endforeach
        </nav>
        <div class="side-user"><span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($nav['user'], 0, 2)) }}</span><span><strong>{{ $nav['user'] }}</strong><small>{{ $nav['role'] }}</small></span></div>
    </aside>
    @endif
    <div class="shell">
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
    </div>
    @stack('scripts')
</body>
</html>
