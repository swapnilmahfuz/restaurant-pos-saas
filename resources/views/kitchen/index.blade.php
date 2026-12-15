@extends('layout')
@section('title', 'Kitchen · '.$counter->branch->name)
@push('head')<meta http-equiv="refresh" content="10">@endpush
@section('content')
    <nav class="pos-nav" aria-label="Kitchen workspace">
        <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Reload</a>
    </nav>
    @include('kitchen.overdue', ['overdue' => \App\Domain\Kitchen\Tickets::overdue($counter), 'link' => false])
    <p>This board reloads every 10 seconds. Tickets show no prices.</p>
    <div class="ticket-grid">
    @forelse ($tickets as $ticket)
        @php($minutes = (int) \Illuminate\Support\Carbon::parse($ticket->created_at)->diffInMinutes(now()))
        <article class="ticket st-{{ $ticket->preparation_status }} @if ($minutes >= \App\Domain\Kitchen\Tickets::OVERDUE_MINUTES && $ticket->preparation_status !== 'ready') late @endif">
            <h2>@include('kitchen.token', ['token' => $ticket->collection_token]) #{{ $ticket->day_number }}
                @if ($ticket->table) · Table {{ $ticket->table }} @endif
</h2>
            @if ($ticket->additional)<p><span class="additional">ADDITIONAL ORDER</span></p>@endif
            @if ($ticket->note)<p class="order-note"><strong>Order note:</strong> {{ $ticket->note }}</p>@endif
            <p>{{ $ticket->preparation_status === 'ready' ? 'Ready' : 'Preparing' }} · waiting {{ $minutes }} min</p>
            <ul>
                @foreach ($ticket->lines as $line)
                    <li><strong>{{ $line->quantity }} × {{ $line->product_name }}</strong>@if ($line->note) — {{ $line->note }}@endif</li>
                @endforeach
            </ul>
            @if ($counter->branch->kitchen_output !== 'print')
                <div class="ticket-actions">
                    @if ($ticket->preparation_status !== 'ready')
                        <form method="POST" action="{{ route('staff.kitchen.advance', [$counter->branch, $ticket->id, 'ready']) }}">@csrf<button type="submit">Food ready</button></form>
                    @else
                        <span class="pill ok">Food ready</span>
                    @endif
                    @if ($counter->can('orders.deliver'))
                        <form method="POST" action="{{ route('staff.pos.serve', [$counter->branch, $ticket->id]) }}">@csrf<input type="hidden" name="back" value="kitchen"><button type="submit" @disabled($ticket->preparation_status !== 'ready') title="Mark food ready first">Delivered</button></form>
                    @endif
                </div>
            @endif
            @if ($counter->branch->kitchen_output !== 'kds')
                <p><a href="{{ route('staff.kitchen.ticket', [$counter->branch, $ticket->id]) }}">Print ticket</a></p>
            @endif
        </article>
    @empty
        <p>No tickets waiting.</p>
    @endforelse
    </div>
@endsection
