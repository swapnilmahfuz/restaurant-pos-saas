@extends('shop.layout')
@section('title', $branch->restaurant_name)
@section('notitle', '1')
@section('mainclass', 'is-store')
@push('head')
    <script src="{{ asset('shop.js') }}?v={{ @filemtime(public_path('shop.js')) }}" defer></script>
@endpush
@php($money = \App\Domain\Pos\Money::display(...))
@php($initials = mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N} ]/u', '', $branch->restaurant_name), 0, 2)))
@section('shophead')
    <header class="st-top">
        @if ($hasLogo)<img class="st-logo" src="{{ route('shop.logo', $slug) }}" alt="" width="40" height="40">@else<span class="st-logo" aria-hidden="true">{{ $initials }}</span>@endif
        <div class="st-name"><strong>{{ $branch->restaurant_name }}</strong><small>{{ $branch->name }}</small></div>
        <a class="st-acc" href="{{ auth('customer')->check() ? route('shop.orders') : route('shop.signin') }}" aria-label="{{ auth('customer')->check() ? 'My orders' : 'Sign in' }}"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></a>
    </header>
@endsection
@section('content')
    <div class="st-layout">
    <div class="st-main">
        <div class="st-cover" @if (! $branch->delivery_cover_path) role="img" aria-label="No cover photo yet" @endif>
            @if ($branch->delivery_cover_path)<img src="{{ route('shop.cover', $slug) }}" alt="" loading="eager">@else<span class="st-cover-art">@include('shop.art.plate')</span>@endif
        </div>
        <section class="st-info">
            <h1>{{ $branch->restaurant_name }}</h1>
            @if ($branch->delivery_cuisine)<p class="st-cuisine">{{ $branch->delivery_cuisine }}</p>@endif
            <p class="st-meta">
                <span class="{{ $open ? 'st-open' : 'st-closed' }}">● {{ $open ? 'Open now' : 'Closed now' }}</span>
                @if ($open && $closesLine)<span>Orders until {{ $closesLine }}</span>@endif
                <span>🛵 Delivery Tk {{ $money((int) $branch->delivery_charge_minor) }}</span>
                <span>💵 Cash on delivery</span>
            </p>
        </section>
        @if (! $open)<p class="st-closedbox" role="status"><strong>We are not taking home delivery orders right now.</strong> You can look at the menu; please come back later.</p>@endif

        <form method="POST" action="{{ route('shop.review', $slug) }}" id="order-form" data-charge="{{ (int) $branch->delivery_charge_minor }}">
            @csrf
            <label class="st-search" hidden data-js><span class="sr-only">Search this restaurant</span><input type="search" id="st-q" placeholder="Search in {{ $branch->restaurant_name }}" autocomplete="off"></label>
            <p class="st-nores" id="st-nores" hidden>No item matches your search in this restaurant.</p>

            @if ($products->isNotEmpty())
                <h2 class="st-h">What are you craving?</h2>
                <nav class="st-cats" aria-label="Categories">
                    @foreach ($products as $category => $items)
                        @php($pic = $items->firstWhere('photo_path'))
                        <a href="#cat-{{ $loop->index }}"><span class="th">@if ($pic)<img src="{{ route('shop.photo', [$slug, $pic->id]) }}" alt="" loading="lazy" width="64" height="64">@else @include('shop.art.plate') @endif</span>{{ $category }}</a>
                    @endforeach
                </nav>
            @endif

            @if ($popular->isNotEmpty())
                <h2 class="st-h">Popular with customers</h2>
                <div class="st-feat">
                    @foreach ($popular as $product)
                        <a class="st-fcard" href="#item-{{ $product->id }}"><span class="img">@if ($product->photo_path)<img src="{{ route('shop.photo', [$slug, $product->id]) }}" alt="" loading="lazy" width="160" height="105">@else @include('shop.art.plate') @endif</span><span class="b"><span class="badge">Popular</span><b>{{ $product->name }}</b><span class="price">Tk {{ $money((int) $product->price_minor) }}</span></span></a>
                    @endforeach
                </div>
            @endif

            <nav class="st-stick" id="st-stick" aria-label="Menu sections">
                @foreach ($products as $category => $items)<a href="#cat-{{ $loop->index }}" data-id="cat-{{ $loop->index }}">{{ $category }}</a>@endforeach
            </nav>

            @forelse ($products as $category => $items)
                <section class="st-sec" id="cat-{{ $loop->index }}" data-section>
                    <h2 class="st-h">{{ $category }}</h2>
                    <div class="st-menu">
                        @foreach ($items as $product)
                            <article class="st-item" id="item-{{ $product->id }}" data-search="{{ mb_strtolower($product->name.' '.$product->description) }}">
                                <div class="img">@if ($product->photo_path)<img src="{{ route('shop.photo', [$slug, $product->id]) }}" alt="" loading="lazy" width="104" height="104">@else @include('shop.art.plate') @endif</div>
                                <div class="t">
                                    <b>{{ $product->name }}</b>
                                    @if ($product->description)<p>{{ $product->description }}</p>@endif
                                    <div class="pr">
                                        <span class="price">Tk {{ $money((int) $product->price_minor) }}</span>
                                        @if ($open)
                                            <label class="qty" data-price="{{ (int) $product->price_minor }}"><span class="sr-only">Quantity of {{ $product->name }}</span><input type="number" name="items[{{ $product->id }}][quantity]" min="0" max="20" value="{{ $cart[$product->id]['quantity'] ?? 0 }}" inputmode="numeric"></label>
                                        @else<span class="st-na">Closed</span>@endif
                                    </div>
                                    @if ($open)<label class="st-note">Note <input name="items[{{ $product->id }}][note]" maxlength="120" value="{{ $cart[$product->id]['note'] ?? '' }}"></label>@endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @empty
                <p>No items are available right now.</p>
            @endforelse
            @if ($open)
                <div class="st-bar" id="st-bar"><button type="submit" class="st-barbtn"><span id="st-bar-q">View cart</span><span>Order now</span><span id="st-bar-t"></span></button></div>
            @endif
        </form>

        <section id="explore">
            <h2 class="st-h">Explore other restaurants</h2>
            @forelse ($others as $other)
                @if ($loop->first)<div class="st-explore">@endif
                <a class="st-rcard" href="{{ route('shop.show', $other->delivery_slug) }}">
                    <span class="img">@if ($other->delivery_cover_path)<img src="{{ route('shop.cover', $other->delivery_slug) }}" alt="" loading="lazy" width="320" height="110">@else @include('shop.art.plate') @endif<span class="tag">{{ $other->accepting ? 'Open' : 'Closed now' }}</span></span>
                    <span class="b"><b>{{ $other->restaurant_name }}</b><small>{{ $other->delivery_cuisine ?: $other->branch_name }} · Delivery Tk {{ $money((int) $other->delivery_charge_minor) }}</small></span>
                </a>
                @if ($loop->last)</div>@endif
            @empty
                <p class="muted">No other restaurants are listed yet.</p>
            @endforelse
        </section>
    </div>
    </div>
@endsection
