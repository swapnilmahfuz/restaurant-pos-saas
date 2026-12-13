@extends('guest.layout')
@section('title', $table->restaurant_name.' · Table '.$table->code)
@section('content')
    <p>{{ $table->branch_name }}. Choose your items and send them to the staff. <strong>This is a request, not a confirmed order.</strong> A staff member will come to your table to check and confirm it.</p>
    <form method="POST" action="{{ route('guest.submit', $token) }}">
        @csrf
        <input type="hidden" name="key" value="{{ $key }}">
        @forelse ($products as $category => $items)
            <fieldset>
                <legend>{{ $category }}</legend>
                @foreach ($items as $product)
                    <div class="cart-row">
                        <strong>{{ $product->name }} · {{ \App\Domain\Pos\Money::display((int) $product->price_minor) }}</strong>
                        @if ($product->description)<small>{{ $product->description }}</small>@endif
                        <label>Quantity <input type="number" name="items[{{ $product->id }}][quantity]" min="0" max="20" value="0"></label>
                        <label>Note <input name="items[{{ $product->id }}][note]" maxlength="120"></label>
                    </div>
                @endforeach
            </fieldset>
        @empty
            <p>No items are available right now.</p>
        @endforelse
        <label>Note for the staff (optional) <input name="note" maxlength="250"></label>
        @if ($askCustomer)
            <fieldset>
                <legend>About you (optional)</legend>
                <p><small>You do not have to give these to order. They are used only to recognise you on a later visit.</small></p>
                <label>Name <input name="customer_name" maxlength="80" autocomplete="name"></label>
                <label>Phone <input name="customer_phone" maxlength="25" inputmode="tel" autocomplete="tel"></label>
                <label class="option"><input type="checkbox" name="marketing_consent" value="1"> You may send me offers and news (separate from your order; you can say no and still order)</label>
            </fieldset>
        @endif
        <button type="submit">Send request to staff</button>
    </form>
@endsection
