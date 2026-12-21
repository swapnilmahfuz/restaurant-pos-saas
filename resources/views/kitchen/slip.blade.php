@php($duplicate = $duplicate ?? ! request()->boolean('original'))
@php($hasToken = $ticket->collection_token !== null && $ticket->collection_token !== '')
<article class="ticket kot kot-{{ $counter->branch->receipt_width === 58 ? 58 : 80 }} {{ \App\Domain\Pos\SlipSize::kitchen($counter->branch) }}">
    <div class="kot-head"><span class="kot-heading">KITCHEN TOKEN</span>@if ($duplicate)<span class="slip-badge">DUPLICATE</span>@endif</div>
    @if ($ticket->additional)<p class="kot-banner"><span class="additional">ADDITIONAL ORDER</span></p>@endif
    <div class="kot-top">
        @php($big = $hasToken ? (string) $ticket->collection_token : (string) ($ticket->day_number ?? '—'))
        <p @class(['kot-token', 'tok-long' => mb_strlen($big) > 3]) aria-label="{{ $hasToken ? 'Token' : 'Order' }} {{ $big }}">{{ $big }}</p>
        <div class="kot-side">
            @if ($ticket->home)<p class="kot-type">HOME DELIVERY</p>@elseif ($ticket->order_type)<p class="kot-type">{{ strtoupper(\App\Domain\Pos\Billing::ORDER_TYPES[$ticket->order_type] ?? $ticket->order_type) }}</p>@endif
            <p class="kot-time">{{ \Illuminate\Support\Carbon::parse($ticket->created_at)->timezone('Asia/Dhaka')->format('h:i A') }}</p>
        </div>
    </div>
    <p class="kot-support">@unless ($hasToken)No token · @endunless Order #{{ $ticket->order_ref }}@if ($ticket->table) · Table {{ $ticket->table }}@endif</p>
    <hr class="thick">
    <ul>
        @foreach ($ticket->lines as $line)
            <li><span class="kot-qty">{{ $line->quantity }} ×</span><span class="kot-item">{{ $line->product_name }}@if ($line->note)<span class="kot-note">NOTE: {{ $line->note }}</span>@endif</span></li>
        @endforeach
    </ul>
    @if ($ticket->note)<hr class="dash"><p class="kot-note kot-order-note">NOTE: {{ $ticket->note }}</p>@endif
</article>
