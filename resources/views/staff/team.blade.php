@extends('layout')
@section('title', 'Team')
@section('content')
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    <p><a href="{{ route('staff.home') }}">Back</a></p>
    <ul>
        @foreach ($members as $member)
            <li>
                <details>
                    <summary>{{ $member->name }} · {{ $member->email }} · {{ \App\Domain\Commercial\ModuleCatalog::roleLabel($member->role) }} @unless ($member->is_active) · Inactive @endunless</summary>
                    <form method="POST" action="{{ route('staff.team.password', $member->id) }}" autocomplete="off">
                        @csrf
                        <label>New password (at least 6 characters)
                            <input type="password" name="password" required minlength="6" maxlength="72" autocomplete="new-password">
                        </label>
                        <button type="submit">Reset password</button>
                    </form>
                </details>
            </li>
        @endforeach
    </ul>
@endsection
