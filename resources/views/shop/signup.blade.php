@extends('shop.layout')
@section('title', 'Create your account')
@section('content')
    <p>One account for every restaurant that delivers. Your mobile number is your ID.</p>
    <form method="POST" action="{{ route('shop.signup') }}">
        @csrf
        <input type="hidden" name="next" value="{{ $next }}">
        <label>Your name <input name="name" value="{{ old('name') }}" required maxlength="80" autocomplete="name"></label>
        <label>Mobile number <input name="phone" value="{{ old('phone') }}" required maxlength="25" inputmode="tel" autocomplete="tel"></label>
        <label>Email (optional, only used if you forget your password) <input type="email" name="email" value="{{ old('email') }}" maxlength="120" autocomplete="email"></label>
        <label>Password (at least 8 characters) <input type="password" name="password" required minlength="8" maxlength="100" autocomplete="new-password"></label>
        <label>Password again <input type="password" name="password_confirmation" required minlength="8" maxlength="100" autocomplete="new-password"></label>
        <button type="submit" class="shop-primary">Create account</button>
    </form>
    <p>Already have an account? <a href="{{ route('shop.signin', ['next' => $next]) }}">Sign in</a></p>
@endsection
