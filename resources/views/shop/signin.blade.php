@extends('shop.layout')
@section('title', 'Sign in')
@section('content')
    <form method="POST" action="{{ route('shop.signin') }}">
        @csrf
        <input type="hidden" name="next" value="{{ $next }}">
        <label>Mobile number <input name="phone" value="{{ old('phone') }}" required maxlength="25" inputmode="tel" autocomplete="tel"></label>
        <label>Password <input type="password" name="password" required maxlength="100" autocomplete="current-password"></label>
        <button type="submit" class="shop-primary">Sign in</button>
    </form>
    <p><a href="{{ route('shop.forgot') }}">Forgot your password?</a> · <a href="{{ route('shop.signup', ['next' => $next]) }}">Create account</a></p>
@endsection
