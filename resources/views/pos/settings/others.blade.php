@extends('layout')
@section('title', 'Others')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
    <p class="set-lead">Settings that do not fit elsewhere.</p>
        <form method="POST" action="{{ route('staff.pos.settings', $counter->branch) }}">
            @csrf
                <input type="hidden" name="mode" value="{{ $counter->branch->pos_billing_mode }}">
                @foreach ($counter->methods() as $method)<input type="hidden" name="methods[]" value="{{ $method }}">@endforeach
            <div class="set-card">
                <label>Reservation length (minutes) <input type="number" name="reservation_minutes" min="30" max="480" value="{{ $counter->branch->reservation_minutes }}" required></label>
                <label>Stock consumption from recipes
                    <select name="inventory_trigger">
                        @foreach (\App\Domain\Inventory\Consumption::TRIGGERS as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->inventory_trigger === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <button class="set-save">Save</button>
        </form>
    </div>
@endsection
