@extends('layout')
@section('title', 'Kitchen ticket #'.$ticket->day_number)
@section('content')
    <p class="no-print"><button type="button" data-print>Print</button> <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Back to the board</a></p>
    <article class="ticket">
        <h2>#{{ $ticket->day_number }} @if ($ticket->table) · Table {{ $ticket->table }} @endif @if ($ticket->collection_token && (string) $ticket->collection_token !== (string) $ticket->day_number) · Token {{ $ticket->collection_token }} @endif</h2>
        @if ($ticket->additional)<p><span class="additional">ADDITIONAL ORDER</span></p>@endif
        @if ($ticket->note)<p class="order-note"><strong>Order note:</strong> {{ $ticket->note }}</p>@endif
        <p>{{ $counter->branch->name }} · {{ \Illuminate\Support\Carbon::parse($ticket->created_at)->timezone('Asia/Dhaka')->format('d M H:i') }}</p>
        <ul>
            @foreach ($ticket->lines as $line)
                <li><strong>{{ $line->quantity }} × {{ $line->product_name }}</strong>@if ($line->note) — {{ $line->note }}@endif</li>
            @endforeach
        </ul>
    </article>
    <script src="{{ asset('print.js') }}?v={{ @filemtime(public_path('print.js')) }}" defer></script>
@endsection
