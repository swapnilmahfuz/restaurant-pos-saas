@extends('layout')
@section('title', 'Ready to serve')
@push('head')<meta http-equiv="refresh" content="15">@endpush
@section('content')
    @if ($counter->staff->role === 'waiter')
        <nav class="pos-nav"><a href="{{ route('staff.tables.index', $counter->branch) }}">Tables</a></nav>
    @else
        @include('pos.navigation')
    @endif
    <p>Orders the kitchen marked ready. Serving is separate from preparing and from payment.</p>
    @forelse ($tickets as $ticket)
        <article class="ticket">
            <h2>#{{ $ticket->day_number }} @if ($ticket->table) · Table {{ $ticket->table }} @endif @if ($ticket->collection_token && (string) $ticket->collection_token !== (string) $ticket->day_number) · Token {{ $ticket->collection_token }} @endif</h2>
            @if ($ticket->note)<p class="order-note"><strong>Order note:</strong> {{ $ticket->note }}</p>@endif
            <ul>
                @foreach ($ticket->lines as $line)
                    <li>{{ $line->quantity }} × {{ $line->product_name }}
                        @if ($line->served_at) · served
                        @else
                            <form method="POST" action="{{ route('staff.pos.serve', [$counter->branch, $ticket->id]) }}" style="display:inline">@csrf<input type="hidden" name="line" value="{{ $line->id }}"><button type="submit">Served</button></form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('staff.pos.serve', [$counter->branch, $ticket->id]) }}">@csrf<button type="submit">Mark whole order delivered</button></form>
        </article>
    @empty
        <p>Nothing is waiting to be served.</p>
    @endforelse
@endsection
