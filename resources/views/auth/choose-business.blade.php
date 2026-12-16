@extends('layout')
@section('title', 'Sign in')
@section('content')
    <div class="login-card">
        <h2 class="login-title">Choose your business</h2>
        <p class="login-caption">This sign-in belongs to more than one business.</p>
        <div class="profiles">
            @foreach ($choices as $choice)
                <form method="POST" class="choice" action="{{ route('staff.login.choose.submit') }}">
                    @csrf
                    <input type="hidden" name="staff" value="{{ $choice->id }}">
                    <button type="submit" class="profile-choice">
                        <span aria-hidden="true">{{ mb_strtoupper(mb_substr($choice->restaurant->name, 0, 1)) }}</span>
                        <strong>{{ $choice->restaurant->name }}</strong><small>{{ ucfirst($choice->role) }}</small>
                    </button>
                </form>
            @endforeach
        </div>
        <p class="login-links"><a href="{{ route('staff.login') }}">Back to sign in</a></p>
    </div>
@endsection
