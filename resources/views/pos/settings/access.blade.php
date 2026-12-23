@extends('layout')
@section('title', 'Who may do what')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
        <p class="set-lead">Press a role to see and change what it can do. Owners can always do everything. Applies to the whole restaurant.</p>
            <form method="POST" action="{{ route('staff.pos.permissions', $counter->branch) }}">
                @csrf
                @foreach (\App\Domain\Pos\Permissions::ROLES as $role)
                    @php($allowedCount = collect($permissions[$role])->filter()->count())
                    <details class="set-role">
                        <summary><span>{{ \App\Domain\Commercial\ModuleCatalog::roleLabel($role) }}</span><small>{{ $allowedCount }} of {{ count($permissions[$role]) }} allowed</small></summary>
                        <div class="set-checks">
                        @foreach (\App\Domain\Pos\Permissions::ACTIONS as $code => $label)
                            <label class="option"><input type="checkbox" name="allow[{{ $role }}][]" value="{{ $code }}" @checked($permissions[$role][$code])> {{ $label }}</label>
                        @endforeach
                        </div>
                    </details>
                @endforeach
                <button class="set-save">Save permissions</button>
            </form>
        
    </div>
@endsection
