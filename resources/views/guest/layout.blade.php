<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Order at your table</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/icons/favicon-16.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ @filemtime(public_path('app.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/shop.css') }}?v={{ @filemtime(public_path('css/shop.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/guest.css') }}?v={{ @filemtime(public_path('css/guest.css')) }}">
    @stack('head')
</head>
<body class="shop guest">
    @hasSection('guesthead')
        @yield('guesthead')
    @endif
    <main class="shop-main @yield('mainclass')">
        @if ($errors->any())
            <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @yield('content')
        <footer class="gu-foot">Software provider: <a href="{{ config('landing.provider_url') }}" target="_blank" rel="noopener">{{ parse_url(config('landing.provider_url'), PHP_URL_HOST) }}</a></footer>
    </main>
</body>
</html>
