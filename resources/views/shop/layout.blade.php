<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Order food</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32.png">
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ @filemtime(public_path('app.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/shop.css') }}?v={{ @filemtime(public_path('css/shop.css')) }}">
    @stack('head')
</head>
<body class="shop">
    @hasSection('shophead')
        @yield('shophead')
    @else
    <header class="shop-head">
        <strong>Order food</strong>
        <nav aria-label="Account">
            @if (auth('customer')->check())
                <a href="{{ route('shop.orders') }}">My orders</a>
                <form method="POST" action="{{ route('shop.signout') }}">@csrf <button type="submit">Sign out</button></form>
            @else
                <a href="{{ route('shop.signin') }}">Sign in</a>
            @endif
        </nav>
    </header>
    @endif
    <main class="shop-main @yield('mainclass')">
        @hasSection('notitle')@else<h1>@yield('title')</h1>@endif
        @if (session('status'))<p role="status" class="shop-flash">{{ session('status') }}</p>@endif
        @if ($errors->any())
            <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @yield('content')
    </main>
    @yield('afterMain')
    @php($homeSlug = $slug ?? session('shop_last'))
    <nav class="shop-nav" aria-label="Main">
        <a href="{{ $homeSlug ? route('shop.show', $homeSlug) : route('shop.orders') }}" @class(['cur' => request()->routeIs('shop.show')])><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 11l8-7 8 7v9H4z"/></svg>Home</a>
        <a href="{{ $homeSlug ? route('shop.show', $homeSlug).'#explore' : route('shop.orders') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>Explore</a>
        <a href="{{ route('shop.orders') }}" @class(['cur' => request()->routeIs('shop.orders', 'shop.order')])><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/></svg>Orders</a>
        <a href="{{ auth('customer')->check() ? route('shop.orders') : route('shop.signin') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>{{ auth('customer')->check() ? 'Profile' : 'Sign in' }}</a>
    </nav>
</body>
</html>
