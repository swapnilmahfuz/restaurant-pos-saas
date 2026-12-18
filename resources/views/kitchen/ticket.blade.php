@extends('layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
@endpush
@section('title', 'Kitchen ticket #'.$ticket->order_ref)
@section('content')
    <p class="no-print"><button type="button" data-print>Print</button> <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Back to the board</a></p>
    <article class="ticket kot">
        <p class="kot-heading">KITCHEN TOKEN</p>
        @if ($ticket->additional)<p class="kot-additional"><span class="additional">ADDITIONAL ORDER</span></p>@endif
        <p class="kot-support">Order #{{ $ticket->order_ref }}@if ($ticket->table) · Table {{ $ticket->table }}@endif</p>
        @if ($ticket->home)<p class="kot-type">HOME DELIVERY</p>@elseif ($ticket->order_type)<p class="kot-type">{{ strtoupper(\App\Domain\Pos\Billing::ORDER_TYPES[$ticket->order_type] ?? $ticket->order_type) }}</p>@endif
        <p class="kot-time">{{ \Illuminate\Support\Carbon::parse($ticket->created_at)->timezone('Asia/Dhaka')->format('h:i A') }}</p>
        @if ($ticket->collection_token !== null && $ticket->collection_token !== '')<p class="kot-token" aria-label="Token {{ $ticket->collection_token }}">{{ $ticket->collection_token }}</p>@endif
        <hr>
        <ul>
            @foreach ($ticket->lines as $line)
                <li><span class="kot-qty">{{ $line->quantity }} ×</span> <span class="kot-item">{{ $line->product_name }}</span>@if ($line->note)<span class="kot-note">NOTE: {{ $line->note }}</span>@endif</li>
            @endforeach
        </ul>
        @if ($ticket->note)<p class="kot-note">NOTE: {{ $ticket->note }}</p>@endif
    </article>
    <script src="{{ asset('print.js') }}?v={{ @filemtime(public_path('print.js')) }}" defer></script>
@endsection
