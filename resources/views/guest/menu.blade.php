@extends('guest.layout')
@section('title', $table->restaurant_name.' · Table '.$table->code)
@section('mainclass', 'is-store')
@push('head')
    <script src="{{ asset('shop.js') }}?v={{ @filemtime(public_path('shop.js')) }}" defer></script>
@endpush
@php($money = \App\Domain\Pos\Money::display(...))
@section('guesthead')@include('guest._head')@endsection
@section('content')
    <div class="st-layout"><div class="st-main">
        <div class="gu-hero">
            <div><h1>Welcome 👋</h1><p>Choose your food, then place your order. No app needed.</p></div>
            <span class="gu-plate" aria-hidden="true">@include('shop.art.plate')</span>
        </div>
        <p class="gu-note" role="note">Staff will come to Table {{ $table->code }} to confirm your order. Nothing is charged now.</p>

        <form method="POST" action="{{ route('guest.review', $token) }}" id="order-form" data-charge="0">
            @csrf
            <label class="st-search" hidden data-js><span class="sr-only">Search the menu</span><input type="search" id="st-q" placeholder="Search food" autocomplete="off"></label>
            <p class="st-nores" id="st-nores" hidden>No item matches your search.</p>
            <nav class="st-stick" id="st-stick" aria-label="Menu sections">
                @foreach ($products as $category => $items)<a href="#cat-{{ $loop->index }}" data-id="cat-{{ $loop->index }}">{{ $category }}</a>@endforeach
            </nav>
            @forelse ($products as $category => $items)
                <section class="st-sec" id="cat-{{ $loop->index }}" data-section>
                    <h2 class="st-h">{{ $category }}</h2>
                    <div class="st-menu">
                        @foreach ($items as $product)
                            <article class="st-item" id="item-{{ $product->id }}" data-search="{{ mb_strtolower($product->name.' '.$product->description) }}">
                                <div class="img">@if ($product->photo_path)<img src="{{ route('guest.photo', [$token, $product->id]) }}" alt="" loading="lazy" width="104" height="104">@else @include('shop.art.plate') @endif</div>
                                <div class="t">
                                    <b>{{ $product->name }}</b>
                                    @if ($product->description)<p>{{ $product->description }}</p>@endif
                                    <div class="pr">
                                        <span class="price">Tk {{ $money((int) $product->price_minor) }}</span>
                                        <label class="qty" data-price="{{ (int) $product->price_minor }}"><span class="sr-only">Quantity of {{ $product->name }}</span><input type="number" name="items[{{ $product->id }}][quantity]" min="0" max="20" value="{{ $cart[$product->id]['quantity'] ?? 0 }}"></label>
                                    </div>
                                    <label class="st-note">Note <input name="items[{{ $product->id }}][note]" maxlength="120" value="{{ $cart[$product->id]['note'] ?? '' }}"></label>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @empty
                <p class="gu-empty">No food is available right now. Please ask the staff.</p>
            @endforelse
            @if ($products->isNotEmpty())
                <div class="st-bar" id="st-bar"><button type="submit" class="st-barbtn"><span id="st-bar-q">View order</span><span>Review order</span><span id="st-bar-t"></span></button></div>
            @endif
        </form>
    </div></div>
@endsection
