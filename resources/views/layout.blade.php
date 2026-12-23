@php($theme = auth('staff')->check() && auth('staff')->user()->theme === 'dark' ? 'dark' : 'light')
@php($nav = \App\Support\Sidebar::build(request()))
@php($accent = $nav['accent'] ?? 'clay')
<!doctype html>
<html lang="en" data-theme="{{ $theme }}" data-accent="{{ $accent }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Restaurant POS</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/icons/favicon-16.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ @filemtime(public_path('app.css')) }}">
    @if ($theme === 'dark')<link rel="stylesheet" href="{{ asset('css/dark.css') }}?v={{ @filemtime(public_path('css/dark.css')) }}">@endif
    @stack('head')
</head>
<body @class(['has-sidebar' => ! empty($nav)])>
    @if (! empty($nav))
    <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Open menu">
    <input type="checkbox" id="side-min" class="side-min" aria-label="Minimize the menu">
    <aside class="sidebar" aria-label="Workspace">
        <a class="side-brand" href="{{ auth('central')->check() ? route('central.home') : route('staff.home') }}">
            <span class="logo" aria-hidden="true">{{ mb_strtoupper(mb_substr($nav['title'], 0, 1)) }}</span>
            <span class="side-text"><strong>{{ $nav['title'] }}</strong><small>{{ $nav['subtitle'] }}</small></span>
        </a>
        <label for="side-min" class="side-min-btn" title="Minimize or show the menu"><span aria-hidden="true">«</span><span class="sr-only">Minimize or show the menu</span></label>
        <nav aria-label="Main navigation">
            @foreach ($nav['groups'] as $group)
                <p class="side-heading">{{ $group['heading'] }}</p>
                <ul class="side-links">
                    @foreach ($group['items'] as $item)
                        @if (! empty($item['children']))
                            <li><details class="side-modules" @if ($item['active']) open @endif>
                                <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $item['icon'] }}"/></svg>{{ $item['label'] }}<svg class="caret" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary>
                                <ul class="side-links side-sub">
                                    @foreach ($item['children'] as $child)
                                        <li><a href="{{ $child['url'] }}" @if ($child['active']) aria-current="page" @endif><span class="dot" aria-hidden="true"></span>{{ $child['label'] }}@if (! empty($child['badge'])) <span id="pending-count" data-url="{{ $child['badge']['url'] }}">({{ $child['badge']['count'] }})</span>@endif</a></li>
                                    @endforeach
                                </ul>
                            </details></li>
                        @else
                            <li><a href="{{ $item['url'] }}" title="{{ $item['label'] }}" @if ($item['active']) aria-current="page" @endif><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $item['icon'] }}"/></svg>{{ $item['label'] }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endforeach
            @if (! empty($nav['modules']))
                <p class="side-heading">Modules</p>
                <details class="side-modules" @if ($nav['modules']['open']) open @endif>
                    <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $nav['modules']['icon'] }}"/></svg>{{ $nav['modules']['label'] }}<svg class="caret" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary>
                    <ul class="side-links side-sub">
                        @foreach ($nav['modules']['items'] as $item)
                            <li><a href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $item['icon'] }}"/></svg>{{ $item['label'] }}</a></li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </nav>
        <div class="side-user"><span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($nav['user'], 0, 2)) }}</span><span class="side-text"><strong>{{ $nav['user'] }}</strong><small>{{ $nav['role'] }}</small></span></div>
    </aside>
    <label for="nav-toggle" class="nav-scrim" aria-hidden="true"></label>
    @endif
    <div class="shell">
    <header>
        @if (! empty($nav))
            <label for="nav-toggle" class="menu-btn" aria-label="Menu"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></label>
        @endif
        @if (! empty($nav['accent']))
            <a class="hdr-id" href="{{ route('staff.home', ['workspace' => 1]) }}"><span class="hdr-logo" aria-hidden="true">{{ mb_strtoupper(mb_substr($nav['title'], 0, 1)) }}</span><span class="hdr-name"><strong>{{ $nav['title'] }}</strong><small>{{ $nav['subtitle'] === 'All branches' ? 'All branches' : $nav['subtitle'].' branch' }}</small></span></a>
        @endif
        <a class="brand" href="{{ auth('central')->check() ? route('central.home') : route('staff.home', ['workspace' => 1]) }}">Restaurant POS</a>
        <nav aria-label="Account">
            @if (! empty($nav['deliverySwitch']))
                @if ($nav['deliverySwitch']['url'])
                    <form method="POST" action="{{ $nav['deliverySwitch']['url'] }}" class="delivery-switch">
                        @csrf
                        <input type="hidden" name="on" value="{{ $nav['deliverySwitch']['on'] ? 0 : 1 }}">
                        <button type="submit" @class(['ds-on' => $nav['deliverySwitch']['on'], 'ds-off' => ! $nav['deliverySwitch']['on']]) title="Press to turn home delivery {{ $nav['deliverySwitch']['on'] ? 'off' : 'on' }}"><svg class="ds-ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="17" r="2.6"/><circle cx="18" cy="17" r="2.6"/><path d="M8.6 17H14l2-7h-4l-1.5-3H8M14 10h3.5l.5 7"/></svg><span class="ds-text">Home delivery: {{ $nav['deliverySwitch']['on'] ? 'ON' : 'OFF' }}</span></button>
                    </form>
                @else
                    <span @class(['delivery-switch', 'ds-on' => $nav['deliverySwitch']['on'], 'ds-off' => ! $nav['deliverySwitch']['on']])><svg class="ds-ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="17" r="2.6"/><circle cx="18" cy="17" r="2.6"/><path d="M8.6 17H14l2-7h-4l-1.5-3H8M14 10h3.5l.5 7"/></svg><span class="ds-text">Home delivery: {{ $nav['deliverySwitch']['on'] ? 'ON' : 'OFF' }}</span></span>
                @endif
            @endif
            @if (! empty($nav['brands']))
                <details class="branch-menu brand-menu d-only">
                    <summary><span class="bdot bdot-{{ $accent }}" aria-hidden="true"></span><span class="bn">{{ collect($nav['brands'])->firstWhere('current', true)['name'] ?? $nav['title'] }}</span><svg class="caret" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary>
                    <div class="branch-list">
                        <p class="side-heading">Switch brand</p>
                        @foreach ($nav['brands'] as $other)
                            <form method="POST" action="{{ route('staff.brand.switch') }}">
                                @csrf
                                <input type="hidden" name="staff" value="{{ $other['staff'] }}">
                                <button type="submit" @if ($other['current']) aria-current="true" @endif><span class="bdot bdot-{{ $other['accent'] }}" aria-hidden="true"></span>{{ $other['name'] }}</button>
                            </form>
                        @endforeach
                    </div>
                </details>
            @endif
            @if (! empty($nav['branches']))
                <details class="branch-menu">
                    <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13M9 21v-6h6v6"/></svg><span class="bn">{{ $nav['current'] }}</span><svg class="caret" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary>
                    <div class="branch-list">
                        @if (! empty($nav['brands']))
                            <div class="m-only">
                                <p class="side-heading">Switch brand</p>
                                @foreach ($nav['brands'] as $other)
                                    <form method="POST" action="{{ route('staff.brand.switch') }}">
                                        @csrf
                                        <input type="hidden" name="staff" value="{{ $other['staff'] }}">
                                        <button type="submit" @if ($other['current']) aria-current="true" @endif><span class="bdot bdot-{{ $other['accent'] }}" aria-hidden="true"></span>{{ $other['name'] }}</button>
                                    </form>
                                @endforeach
                            </div>
                        @endif
                        <p class="side-heading">Switch branch</p>
                        @foreach ($nav['branches'] as $other)
                            <a href="{{ $other['url'] }}" @if ($other['current']) aria-current="true" @endif>{{ $other['name'] }}</a>
                        @endforeach
                        @if (! empty($nav['combined']))
                            <a href="{{ $nav['combined']['url'] }}" @if ($nav['combined']['active']) aria-current="true" @endif>All branches <small>Combined view</small></a>
                        @endif
                    </div>
                </details>
            @endif
            @if (auth('staff')->check())
                <form method="POST" action="{{ route('staff.theme') }}" class="theme-form d-only">
                    @csrf
                    <input type="hidden" name="theme" value="{{ $theme === 'dark' ? 'light' : 'dark' }}">
                    <button type="submit" class="theme-btn" aria-label="Switch to {{ $theme === 'dark' ? 'light' : 'dark' }} mode" title="Switch to {{ $theme === 'dark' ? 'light' : 'dark' }} mode">
                        @if ($theme === 'dark')<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>@else<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>@endif
                    </button>
                </form>
            @endif
            @if (auth('staff')->check() || auth('central')->check())
                <form method="POST" action="{{ route('logout') }}" class="d-only">
                    @csrf
                    <button type="submit">Sign out</button>
                </form>
                <details class="more-menu m-only">
                    <summary aria-label="More"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.3"/><circle cx="12" cy="12" r="1.3"/><circle cx="19" cy="12" r="1.3"/></svg></summary>
                    <div class="branch-list more-list">
                        <p class="side-heading">Account</p>
                        @if (auth('staff')->check())
                            <form method="POST" action="{{ route('staff.theme') }}">
                                @csrf
                                <input type="hidden" name="theme" value="{{ $theme === 'dark' ? 'light' : 'dark' }}">
                                <button type="submit">{{ $theme === 'dark' ? 'Light mode' : 'Dark mode' }}</button>
                            </form>
                            <a href="{{ route('staff.password') }}">My settings</a>
                        @endif
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="more-out">Sign out</button>
                        </form>
                    </div>
                </details>
            @endif
        </nav>
    </header>
    @if (! empty($nav['alerts']))<button type="button" id="guest-bar" class="guest-bar" hidden></button>@endif
    <main @class(['wide-workspace' => request()->routeIs('staff.pos.counter')])>
        @hasSection('actions')
            <div class="page-head"><h1>@yield('title')</h1><div class="page-actions">@yield('actions')</div></div>
        @else
            <h1>@yield('title')</h1>
        @endif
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
    @if (! empty($nav['alerts']))
        <div id="guest-scrim" class="guest-scrim"></div>
        <div id="guest-alerts" @if (! empty($nav['alerts']['url'])) data-url="{{ $nav['alerts']['url'] }}" @endif @if (! empty($nav['alerts']['delivery'])) data-delivery-url="{{ $nav['alerts']['delivery'] }}" @endif data-csrf="{{ csrf_token() }}" aria-live="assertive"></div>
        <script src="{{ asset('guest-alerts.js') }}?v={{ @filemtime(public_path('guest-alerts.js')) }}" defer></script>
    @endif
    @stack('scripts')
</body>
</html>
