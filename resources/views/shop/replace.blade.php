@extends('shop.layout')
@section('title', 'Start a new cart?')
@section('content')
    <p>You already have items from <strong>{{ $old->restaurant_name ?? 'another restaurant' }}</strong> in your cart. One order can come from only one restaurant, so adding from <strong>{{ $branch->restaurant_name }}</strong> will clear your current cart.</p>
    <form method="POST" action="{{ route('shop.replace.choose', $slug) }}" class="st-choice">
        @csrf
        <button type="submit" name="choice" value="keep">Keep my cart</button>
        <button type="submit" name="choice" value="new" class="shop-primary">Clear and start new</button>
    </form>
@endsection
