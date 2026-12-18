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
    <main class="shop-main">
        <h1>@yield('title')</h1>
        @if (session('status'))<p role="status" class="shop-flash">{{ session('status') }}</p>@endif
        @if ($errors->any())
            <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @yield('content')
    </main>
</body>
</html>
