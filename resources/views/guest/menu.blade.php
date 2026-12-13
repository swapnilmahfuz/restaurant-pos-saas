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
        <button type="submit">Send request to staff</button>
    </form>
@endsection
