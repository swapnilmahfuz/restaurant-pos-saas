@extends('shop.layout')
@section('title', 'Forgot your password')
@section('content')
    @if (session('sent'))
        <p role="status">If an account with that number has an email address saved, we have sent a link to choose a new password. It works once and expires in 60 minutes.</p>
    @endif
    <form method="POST" action="{{ route('shop.forgot') }}">
        @csrf
        <label>Mobile number <input name="phone" required maxlength="25" inputmode="tel" autocomplete="tel"></label>
        <button type="submit" class="shop-primary">Send reset link</button>
    </form>
    <p><small>No email saved on your account? A restaurant cannot change your password. Please contact Stone Box support.</small></p>
@endsection
