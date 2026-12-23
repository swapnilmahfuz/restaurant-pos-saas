@extends('layout')
@section('title', 'Sign in')
@section('content')
    <div class="login-card">
        <h2 class="login-title">Where to?</h2>
        <p class="login-caption">This sign-in has more than one place.</p>
        <div class="profiles">
            @if ($admin)
                <form method="POST" class="choice" action="{{ route('staff.login.choose.submit') }}">
                    @csrf
                    <input type="hidden" name="central" value="1">
                    <button type="submit" class="profile-choice">
                        <span aria-hidden="true">C</span>
                        <strong>Central administration</strong><small>Administrator</small>
                    </button>
                </form>
            @endif
            @foreach ($choices as $choice)
                <form method="POST" class="choice" action="{{ route('staff.login.choose.submit') }}">
                    @csrf
                    <input type="hidden" name="staff" value="{{ $choice->id }}">
                    <button type="submit" class="profile-choice">
                        <span aria-hidden="true">{{ mb_strtoupper(mb_substr($choice->restaurant->name, 0, 1)) }}</span>
                        <strong>{{ $choice->restaurant->name }}</strong><small>{{ \App\Domain\Commercial\ModuleCatalog::roleLabel($choice->role) }}</small>
                    </button>
                </form>
            @endforeach
        </div>
        <p class="login-links"><a href="{{ route('staff.login') }}">Back to sign in</a></p>
    </div>
@endsection
