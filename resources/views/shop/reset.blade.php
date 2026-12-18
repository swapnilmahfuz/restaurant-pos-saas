@extends('shop.layout')
@section('title', 'Choose a new password')
@section('content')
    @if (! $valid)
        <p role="alert">This link has expired or was already used. <a href="{{ route('shop.forgot') }}">Ask for a new one</a>.</p>
    @else
        <form method="POST" action="{{ route('shop.reset', $token) }}">
            @csrf
            <label>New password (at least 8 characters) <input type="password" name="password" required minlength="8" maxlength="100" autocomplete="new-password"></label>
            <label>Password again <input type="password" name="password_confirmation" required minlength="8" maxlength="100" autocomplete="new-password"></label>
            <button type="submit" class="shop-primary">Change password</button>
        </form>
    @endif
@endsection
