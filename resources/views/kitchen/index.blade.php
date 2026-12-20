@extends('layout')
@section('title', 'Active orders')
@push('head')
    <noscript><meta http-equiv="refresh" content="10"></noscript>
    <link rel="stylesheet" href="{{ asset('css/active.css') }}?v={{ @filemtime(public_path('css/active.css')) }}">
@endpush
@section('content')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($acts = $counter->branch->kitchen_output !== 'print')
    @php($canDeliver = $counter->can('orders.deliver'))
    <div id="live-board" data-every="10">
    @if (session('status'))<p role="status" class="ao-flash">{{ session('status') }}</p>@endif
    @include('kitchen.overdue', ['overdue' => \App\Domain\Kitchen\Tickets::overdue($counter), 'link' => false])
    <p class="ao-sub">Press Ready when the food is made, then Delivered when it is handed over. Ticking items one by one is optional. Delivered clears the order and frees its token; it never means Paid. This board reloads every 10 seconds, so every device stays in step.</p>
    @php($overdueCount = \App\Domain\Kitchen\Tickets::overdue($counter))
    @php($card = fn (string $code) => route('staff.kitchen.index', $view === $code ? [$counter->branch] : [$counter->branch, 'view' => $code]))
    <div class="ao-kpis">
        <a class="ao-kpi" href="{{ $card('preparing') }}" @if ($view === 'preparing') aria-current="true" @endif><span class="ao-ico">…</span><strong>{{ $counts['preparing'] }}</strong><small>Preparing</small></a>
        <a class="ao-kpi" href="{{ $card('ready') }}" @if ($view === 'ready') aria-current="true" @endif><span class="ao-ico">✓</span><strong>{{ $counts['ready'] }}</strong><small>Ready to collect</small></a>
        <a class="ao-kpi {{ $overdueCount ? 'warn' : '' }}" href="{{ $card('overdue') }}" @if ($view === 'overdue') aria-current="true" @endif><span class="ao-ico">!</span><strong>{{ $overdueCount }}</strong><small>Overdue (30+ min)</small></a>
        <a class="ao-kpi" href="{{ $card('delivered') }}" @if ($view === 'delivered') aria-current="true" @endif><span class="ao-ico">▣</span><strong>{{ $counts['delivered'] }}</strong><small>Delivered today</small></a>
    </div>
    @if ($view !== 'active')<p class="ao-sub">Showing: {{ \App\Domain\Kitchen\OrderFlow::VIEWS[$view] }} · <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Show all active orders</a></p>@endif
    <div class="ao-grid">
    @forelse ($tickets as $ticket)
        @php($minutes = (int) \Illuminate\Support\Carbon::parse($ticket->created_at)->diffInMinutes(now()))
        @php($active = $ticket->lines)
        @php($done = $active->whereNotNull('ready_at')->count())
        @php($total = $active->count())
        @php($all = $total > 0 && $done === $total)
        @php($isReady = $ticket->preparation_status === 'ready')
        @php($delivered = $ticket->delivered_at !== null)
        <article class="ao-card @if ($ticket->home) is-home @endif {{ $delivered ? 'st-delivered' : ($isReady ? 'st-ready' : 'st-preparing') }} @if (! $isReady && ! $delivered && $minutes >= \App\Domain\Kitchen\Tickets::OVERDUE_MINUTES) late @endif">
            <div class="ao-top">
                <span class="ao-pill">{{ $delivered ? 'Delivered' : ($isReady ? 'Ready' : 'Preparing') }}</span>
                <small>{{ $delivered ? 'Delivered '.\Illuminate\Support\Carbon::parse($ticket->delivered_at, 'UTC')->timezone('Asia/Dhaka')->format('h:i A').(isset($staff[$ticket->delivered_by]) ? ' · '.$staff[$ticket->delivered_by] : '') : $minutes.' min ago' }}</small>
            </div>
            <h2>@include('kitchen.token', ['token' => $ticket->collection_token]) <span class="ao-ref">Order #{{ $ticket->order_ref }}</span></h2>
            <p class="ao-meta">@if ($ticket->home)<span class="home-badge">HOME DELIVERY</span> @endif{{ strtoupper(str_replace('_', ' ', $ticket->order_type ?? 'dine_in')) }}@if ($ticket->table) · Table {{ $ticket->table }}@endif @if ($ticket->additional)<span class="ao-add">ADDITIONAL ORDER</span>@endif</p>
            @if ($ticket->note)<p class="order-note"><strong>Order note:</strong> {{ $ticket->note }}</p>@endif
            <ul class="ao-lines">
                @foreach ($active as $line)
                    @php($lineReady = $line->ready_at !== null)
                    <li class="{{ $lineReady ? 'on' : '' }}">
                        <span class="ao-item"><strong>{{ $line->quantity }} × {{ $line->product_name }}</strong>@if ($line->note)<small>{{ $line->note }}</small>@endif</span>
                        @if ($acts && ! $isReady && ! $delivered)
                            <form method="POST" action="{{ route('staff.kitchen.line', [$counter->branch, $ticket->id, $line->id]) }}">
                                @csrf <input type="hidden" name="op" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $ticket->kitchen_version }}"><input type="hidden" name="view" value="{{ $view }}"><input type="hidden" name="ready" value="{{ $lineReady ? 0 : 1 }}">
                                <button type="submit" class="ao-line-btn {{ $lineReady ? 'is-ready' : '' }}" aria-pressed="{{ $lineReady ? 'true' : 'false' }}">{{ $lineReady ? '✓ Ready · Undo' : 'Ready' }}</button>
                            </form>
                        @else
                            <span class="ao-line-btn is-ready locked" aria-label="{{ $lineReady ? 'Ready' : 'Not marked' }}">{{ $lineReady ? '✓ Ready' : '—' }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @unless ($delivered)
                <p class="ao-progress"><progress max="{{ max(1, $total) }}" value="{{ $done }}" aria-label="Items ready"></progress> <span>Items ticked: {{ $done }}/{{ $total }}</span></p>
            @endunless
            @if (isset($payments[$ticket->id]))
                <p class="ao-pay {{ $payments[$ticket->id]['paid'] ? 'paid' : 'owing' }}">{{ $payments[$ticket->id]['paid'] ? 'Paid' : 'Not paid · '.$m($payments[$ticket->id]['due']).' due' }}</p>
            @endif
            @if ($acts && ! $delivered)
                <div class="ao-foot">
                    @if (! $isReady)
                        <form method="POST" action="{{ route('staff.kitchen.confirm', [$counter->branch, $ticket->id]) }}">
                            @csrf <input type="hidden" name="op" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $ticket->kitchen_version }}"><input type="hidden" name="view" value="{{ $view }}">
                            <button type="submit" class="ao-ready" @disabled($total === 0)>Ready</button>
                        </form>
                    @elseif ($canDeliver)
                        <form method="POST" action="{{ route('staff.kitchen.deliver', [$counter->branch, $ticket->id]) }}">
                            @csrf <input type="hidden" name="op" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $ticket->kitchen_version }}"><input type="hidden" name="view" value="{{ $view }}">
                            <button type="submit" class="ao-deliver">Delivered</button>
                        </form>
                    @else
                        <span class="ao-ready is-done">✓ Ready</span>
                    @endif
                </div>
                @if ($isReady && in_array($counter->staff->role, ['owner', 'manager'], true))
                    <details class="ao-reopen"><summary>Reopen (mistake)</summary>
                        <form method="POST" action="{{ route('staff.kitchen.reopen', [$counter->branch, $ticket->id]) }}">
                            @csrf <input type="hidden" name="op" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $ticket->kitchen_version }}"><input type="hidden" name="view" value="{{ $view }}">
                            <label>Reason <input name="reason" maxlength="250" required></label><button type="submit">Reopen as Preparing</button>
                        </form>
                    </details>
                @endif
            @endif
            @if ($counter->branch->kitchen_output !== 'kds')
                <p><a href="{{ route('staff.kitchen.ticket', [$counter->branch, $ticket->id]) }}">Print ticket</a></p>
            @endif
        </article>
    @empty
        <p class="ao-empty">{{ $view === 'delivered' ? 'Nothing has been delivered yet today.' : 'No tickets waiting.' }}</p>
    @endforelse
    </div>
    </div>
    <script src="{{ asset('live-board.js') }}?v={{ @filemtime(public_path('live-board.js')) }}" defer></script>
@endsection
