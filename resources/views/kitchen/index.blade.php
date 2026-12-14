@extends('layout')
@section('title', 'Kitchen · '.$counter->branch->name)
@push('head')<meta http-equiv="refresh" content="10">@endpush
@section('content')
    <nav class="pos-nav" aria-label="Kitchen workspace">
        <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Reload</a>
    </nav>
    <p>This board reloads every 10 seconds. Tickets show no prices.</p>
    @forelse ($tickets as $ticket)
        @php($minutes = (int) \Illuminate\Support\Carbon::parse($ticket->created_at)->diffInMinutes(now()))
        <article class="ticket @if ($minutes >= 20 && $ticket->preparation_status !== 'ready') late @endif">
            <h2>#{{ $ticket->day_number }}
                @if ($ticket->table) · Table {{ $ticket->table }} @endif
                @if ($ticket->collection_token && (string) $ticket->collection_token !== (string) $ticket->day_number) · Token {{ $ticket->collection_token }} @endif</h2>
            @if ($ticket->additional)<p><span class="additional">ADDITIONAL ORDER</span></p>@endif
            @if ($ticket->note)<p class="order-note"><strong>Order note:</strong> {{ $ticket->note }}</p>@endif
            <p>{{ ucfirst($ticket->preparation_status) }} · waiting {{ $minutes }} min</p>
            <ul>
                @foreach ($ticket->lines as $line)
                    <li><strong>{{ $line->quantity }} × {{ $line->product_name }}</strong>@if ($line->note) — {{ $line->note }}@endif</li>
                @endforeach
            </ul>
            @if ($counter->branch->kitchen_output !== 'print')
                @if ($ticket->preparation_status === 'queued')
                    <form method="POST" action="{{ route('staff.kitchen.advance', [$counter->branch, $ticket->id, 'preparing']) }}">@csrf<button type="submit">Start preparing</button></form>
                @elseif ($ticket->preparation_status === 'preparing')
                    <form method="POST" action="{{ route('staff.kitchen.advance', [$counter->branch, $ticket->id, 'ready']) }}">@csrf<button type="submit">Mark ready</button></form>
                @else
                    <p>Ready for serving.</p>
                @endif
            @endif
            @if ($counter->branch->kitchen_output !== 'kds')
                <p><a href="{{ route('staff.kitchen.ticket', [$counter->branch, $ticket->id]) }}">Print ticket</a></p>
            @endif
        </article>
    @empty
        <p>No tickets waiting.</p>
    @endforelse
@endsection
