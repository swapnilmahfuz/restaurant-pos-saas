@extends('shop.layout')
@section('title', 'Your order · '.$branch->restaurant_name)
@section('content')
    @if ($missing)<p role="alert">Some items are no longer available and were removed. <a href="{{ route('shop.show', $slug) }}">Check the menu</a>.</p>@endif
    <table class="shop-table">
        @foreach ($lines as $line)
            <tr><td>{{ $line['quantity'] }} × {{ $line['name'] }}@if ($line['note'])<br><small>{{ $line['note'] }}</small>@endif</td><td>{{ \App\Domain\Pos\Money::display($line['price'] * $line['quantity']) }}</td></tr>
        @endforeach
        <tr><td>Delivery charge</td><td>{{ \App\Domain\Pos\Money::display($charge) }}</td></tr>
        <tr><th>Total (cash on delivery)</th><th>{{ \App\Domain\Pos\Money::display($subtotal + $charge) }}</th></tr>
    </table>
    <p><a href="{{ route('shop.show', $slug) }}">Change items</a></p>
    @if (! $open)
        <p class="shop-closed" role="status">We are not taking home delivery orders right now.</p>
    @elseif (! $customer)
        <p>To send your order, sign in or create a free account with your mobile number. You can then follow all your orders in one place.</p>
        <p><a class="shop-primary" href="{{ route('shop.signin', ['next' => '/'.$slug.'/cart']) }}">Sign in</a> <a href="{{ route('shop.signup', ['next' => '/'.$slug.'/cart']) }}">Create account</a></p>
    @elseif ($lines)
        <form method="POST" action="{{ route('shop.submit', $slug) }}">
            @csrf
            <input type="hidden" name="key" value="{{ $key }}">
            <label>Your name <input name="name" value="{{ old('name', $customer->name) }}" required maxlength="80" autocomplete="name"></label>
            <label>Mobile number (the restaurant may call you) <input name="phone" value="{{ old('phone', $customer->phone) }}" required maxlength="25" inputmode="tel" autocomplete="tel"></label>
            <label>Delivery address <textarea name="address" required minlength="8" maxlength="250" rows="3" autocomplete="street-address">{{ old('address') }}</textarea></label>
            <label>Note for the restaurant (optional) <input name="note" maxlength="250" value="{{ old('note') }}"></label>
            <button type="submit" class="shop-primary">Send order request</button>
            <p><small>This is a request. The restaurant may call you, then accepts or declines it. You pay cash to the rider.</small></p>
        </form>
    @endif
@endsection
