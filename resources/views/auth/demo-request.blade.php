@extends('layout')
@section('title', 'Get a free demo')
@section('content')
    <p>Leave your name and phone number. Our team will call you and show you around.</p>
    <form method="POST" action="{{ route('demo.request') }}">
        @csrf
        <label>Your name <input name="name" value="{{ is_string(old('name')) ? old('name') : '' }}" required maxlength="120" autocomplete="name"></label>
        <label>Phone number <input type="tel" name="phone" value="{{ is_string(old('phone')) ? old('phone') : '' }}" required maxlength="30" autocomplete="tel"></label>
        <label>Restaurant name (optional) <input name="restaurant_name" value="{{ is_string(old('restaurant_name')) ? old('restaurant_name') : '' }}" maxlength="120"></label>
        <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
        <button type="submit">Request free demo</button>
    </form>
    @php($phone = \App\Http\Controllers\LandingController::callPhone())
    @if ($phone)<p>Prefer to talk? Call <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><b>{{ $phone }}</b></a>.</p>@endif
    <p><a href="{{ route('landing') }}">Back</a></p>
@endsection
