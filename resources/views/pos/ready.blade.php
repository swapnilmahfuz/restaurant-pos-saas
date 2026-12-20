@extends('layout')
@section('title', 'Ready to serve')
@push('head')<noscript><meta http-equiv="refresh" content="15"></noscript>@endpush
@section('content')
    <div id="live-board" data-every="15">
    @if ($counter->staff->role === 'waiter')
        <nav class="pos-nav"><a href="{{ route('staff.tables.index', $counter->branch) }}">Tables</a></nav>
    @else
        @include('pos.navigation')
    @endif
    <form method="GET" action="{{ route('staff.pos.ready', $counter->branch) }}" class="token-search">
        <label>Customer token <input name="token" value="{{ $token }}" maxlength="40" autocomplete="off" inputmode="text" placeholder="Type the token the customer shows"></label>
        <button type="submit">Find order</button>
    </form>
    @if ($found !== null)
        <section>
            <h2>Token {{ $token }}</h2>
            @forelse ($found as $order)
                <article class="ticket">
                    <h2>@include('kitchen.token', ['token' => $order->collection_token]) #{{ $order->order_ref }} @if ($order->table) · Table {{ $order->table }} @endif</h2>
                    <p>
                        @if (in_array($order->status, ['cancelled', 'refunded'], true)) <strong>{{ ucfirst($order->status) }}</strong> — do not hand over
                        @elseif ($order->delivered_at) <strong>Handed over</strong> at {{ \Illuminate\Support\Carbon::parse($order->delivered_at)->timezone('Asia/Dhaka')->format('H:i') }}
                        @elseif ($order->preparation_status === 'ready') <strong>Ready</strong> — waiting to be handed over
                        @else <strong>{{ ucfirst($order->preparation_status) }}</strong> — not ready yet @endif
                    </p>
                    <ul>@foreach ($order->lines as $line)<li>{{ $line->quantity }} × {{ $line->product_name }}@if ($line->served_at) · served @endif</li>@endforeach</ul>
                    @if ($order->status === 'accepted' && ! $order->delivered_at && $order->preparation_status === 'ready')
                        <form method="POST" action="{{ route('staff.pos.serve', [$counter->branch, $order->id]) }}">@csrf<button type="submit">Hand over the whole order</button></form>
                    @endif
                </article>
            @empty
                <p>No order with this token today.</p>
            @endforelse
        </section>
    @endif
    <p>Orders the kitchen marked ready. Serving is separate from preparing and from payment.</p>
    @forelse ($tickets as $ticket)
        <article class="ticket">
            <h2>@include('kitchen.token', ['token' => $ticket->collection_token]) #{{ $ticket->order_ref }} @if ($ticket->table) · Table {{ $ticket->table }} @endif </h2>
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
    </div>
    <script src="{{ asset('live-board.js') }}?v={{ @filemtime(public_path('live-board.js')) }}" defer></script>
@endsection
