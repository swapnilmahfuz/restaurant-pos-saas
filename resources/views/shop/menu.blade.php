@extends('shop.layout')
@section('title', $branch->restaurant_name)
@section('content')
    <p>{{ $branch->name }} · home delivery · pay cash to the rider · delivery charge {{ \App\Domain\Pos\Money::display((int) $branch->delivery_charge_minor) }}</p>
    @if (! $open)
        <p class="shop-closed" role="status">We are not taking home delivery orders right now. You can look at the menu; please come back later.</p>
    @endif
    <form method="POST" action="{{ route('shop.review', $slug) }}">
        @csrf
        @forelse ($products as $category => $items)
            <fieldset>
                <legend>{{ $category }}</legend>
                @foreach ($items as $product)
                    <div class="cart-row">
                        <strong>{{ $product->name }} · {{ \App\Domain\Pos\Money::display((int) $product->price_minor) }}</strong>
                        @if ($product->description)<small>{{ $product->description }}</small>@endif
                        @if ($open)
                            <label>Quantity <input type="number" name="items[{{ $product->id }}][quantity]" min="0" max="20" value="{{ $cart[$product->id]['quantity'] ?? 0 }}"></label>
                            <label>Note <input name="items[{{ $product->id }}][note]" maxlength="120" value="{{ $cart[$product->id]['note'] ?? '' }}"></label>
                        @endif
                    </div>
                @endforeach
            </fieldset>
        @empty
            <p>No items are available right now.</p>
        @endforelse
        @if ($open)<button type="submit" class="shop-primary">Order now</button>@endif
    </form>
@endsection
