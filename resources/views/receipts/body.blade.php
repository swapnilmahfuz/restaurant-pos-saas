@php
    $money = \App\Domain\Pos\Money::display(...);
    $tk = fn (int $minor): string => '৳'.$money($minor);
    $duplicate = $duplicate ?? false;
    $placed = \Illuminate\Support\Carbon::parse($data['bill']->created_at)->timezone('Asia/Dhaka');
    $type = strtoupper(\App\Domain\Pos\Billing::ORDER_TYPES[$data['order_type']] ?? $data['order_type']);
    if ($data['delivery_channel']) { $type .= ' · '.strtoupper(\App\Domain\Pos\Billing::DELIVERY_CHANNELS[$data['delivery_channel']]); }
    if ($data['table']) { $type .= ' · TABLE '.strtoupper($data['table']); }
@endphp
@if ($data['logo'] && isset($logoUrl))<p class="receipt-logo"><img src="{{ $logoUrl }}" alt="{{ $data['restaurant'] }} logo"></p>@endif
<h2 class="rc-name">{{ $data['restaurant'] }}</h2>
<p class="rc-sub">{{ $data['branch'] }}</p>
@if ($data['header'])<p class="rc-sub">{{ $data['header'] }}</p>@endif
<p class="rc-kind">
    @if ($data['kind'] === 'slip') PAYMENT SLIP — NOT A RECEIPT (UNPAID)
    @elseif ($data['refunded']) RECEIPT — REFUNDED
    @else PAID RECEIPT @endif
</p>
@if ($duplicate)<p class="rc-dup"><span class="slip-badge">DUPLICATE</span></p>@endif
@if ($data['sandbox'])<p class="rc-sub">SANDBOX — not a real sale</p>@endif
@foreach ($data['orders'] as $order)
    <section class="rc-order">
        @if ($order->collection_token !== null && $order->collection_token !== '')
            <p class="rc-label">COLLECTION TOKEN</p>
            <p @class(['rc-token', 'tok-long' => mb_strlen((string) $order->collection_token) > 4])>{{ $order->collection_token }}</p>
        @endif
        <p class="rc-type">{{ $type }}</p>
        <div class="rc-meta"><span>Order #{{ $order->order_ref }}</span><span>{{ $placed->format('d/m/Y H:i:s') }}</span></div>
        <hr class="dash">
        @foreach ($data['lines']->get($order->id, []) as $line)
            @if ($line->quantity > $line->comp_quantity)<div class="rc-line"><span class="rc-item">{{ $line->quantity - $line->comp_quantity }} × {{ $line->product_name }}</span><span class="rc-amt">{{ $tk(($line->quantity - $line->comp_quantity) * $line->unit_price_minor) }}</span></div>@endif
            @if ($line->comp_quantity > 0)<div class="rc-line"><span class="rc-item">{{ $line->comp_quantity }} × {{ $line->product_name }} (complimentary)</span><span class="rc-amt">{{ $tk(0) }}</span></div>@endif
        @endforeach
    </section>
@endforeach
<hr class="dash">
<div class="rc-row"><span>Subtotal</span><span>{{ $tk($data['totals']['subtotal_minor']) }}</span></div>
@foreach (['discount' => 'Discount', 'vat' => 'VAT', 'sd' => 'SD', 'service' => 'Service charge'] as $key => $label)
    @if ($data['totals'][$key.'_minor'] > 0)
        <div class="rc-row"><span>{{ $label }}</span><span>{{ $key === 'discount' ? '-' : '' }}{{ $tk($data['totals'][$key.'_minor']) }}</span></div>
    @endif
@endforeach
@if ($data['totals']['rounding_minor'] !== 0)
    <div class="rc-row"><span>Rounding</span><span>{{ $data['totals']['rounding_minor'] < 0 ? '-' : '' }}{{ $tk(abs($data['totals']['rounding_minor'])) }}</span></div>
@endif
@foreach (['vat_incl' => 'VAT', 'sd_incl' => 'SD', 'service_incl' => 'Service charge'] as $key => $label)
    @if ($data['totals'][$key.'_minor'] > 0)
        <div class="rc-row rc-incl"><span>incl. {{ $label }}</span><span>{{ $tk($data['totals'][$key.'_minor']) }}</span></div>
    @endif
@endforeach
<hr class="solid">
<div class="rc-total"><span>TOTAL</span><span>{{ $tk($data['totals']['total_minor']) }}</span></div>
@foreach ($data['payments'] as $payment)
    <div class="rc-row rc-pay"><span>{{ ucfirst($payment->kind) }} ({{ strtoupper(\App\Domain\Pos\Counter::METHODS[$payment->method] ?? $payment->method) }})</span><span>{{ $tk($payment->amount_minor) }}</span></div>
    @if ($payment->kind === 'payment' && $payment->method === 'cash' && $payment->tendered_minor !== null && $payment->tendered_minor >= $payment->amount_minor)
        <div class="rc-row rc-pay"><span>Received</span><span>{{ $tk($payment->tendered_minor) }}</span></div>
        <div class="rc-row rc-pay"><span>Change</span><span>{{ $tk($payment->tendered_minor - $payment->amount_minor) }}</span></div>
    @endif
@endforeach
@if ($data['footer'])<hr class="dash"><p class="rc-foot">{{ $data['footer'] }}</p>@endif
