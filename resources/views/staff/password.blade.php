@extends('layout')
@section('title', 'Change password')
@section('content')
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    <p><a href="{{ route('staff.home') }}">Back</a></p>
    <form method="POST" action="{{ route('staff.password.update') }}" autocomplete="off">
        @csrf
        <label>Current password <input type="password" name="current_password" required maxlength="72" autocomplete="current-password"></label>
        <label>New password (at least 6 characters) <input type="password" name="password" required minlength="6" maxlength="72" autocomplete="new-password"></label>
        <label>New password again <input type="password" name="password_confirmation" required minlength="6" maxlength="72" autocomplete="new-password"></label>
        <button type="submit">Change password</button>
    </form>
@endsection
