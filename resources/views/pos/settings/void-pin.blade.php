@extends('layout')
@section('title', 'Void PIN')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
    <p class="set-lead">A second password asked when someone cancels, voids or refunds. Only the owner sets it.</p>
        <div class="set-card">
            @if ($voidProtected)
                <p class="hint">A void password is set. It is asked when an order is cancelled, a bill voided or money refunded. Saving a new one replaces it.</p>
            @else
                <p class="notice">No void password is set yet, so cancelling, voiding and refunding are only limited by who may do them. Set one to protect them.</p>
            @endif
            <form method="POST" action="{{ route('staff.pos.void-password', $counter->branch) }}">
                @csrf
                <label>Your own sign-in password <input type="password" name="current_password" autocomplete="current-password" required></label>
                <label>New void password (6 or more characters) <input type="password" name="void_password" autocomplete="new-password" minlength="6" required></label>
                <label>Type it again <input type="password" name="void_password_confirmation" autocomplete="new-password" minlength="6" required></label>
                <button class="set-save">Save void password</button>
            </form>
        </div>
    </div>
@endsection
