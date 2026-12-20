@extends('layout')
@section('title', 'Tax rates')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
        <p class="set-lead">VAT is worked out on the price plus service charge and SD. Tax is worked out before any discount. Rates are created for you when you type VAT, SD or service charge on a food item (Food items). Edit their names or switch them off here.</p>
            @foreach ($rates as $rate)
                <details>
                    <summary>{{ $rate->name }} · {{ \App\Domain\Pos\Tax::KINDS[$rate->kind] }} {{ rtrim(rtrim(number_format($rate->rate_bp / 100, 2), '0'), '.') }}% @unless ($rate->is_active) (inactive) @endunless</summary>
                    @include('pos.tax-form', ['rate' => $rate])
                </details>
            @endforeach
            <h2 class="set-sub">Add a tax rate</h2>
            @include('pos.tax-form', ['rate' => null])
        
    </div>
@endsection
