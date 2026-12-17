@php($money = \App\Domain\Pos\Money::display(...))
@if ($data['logo'] && isset($logoUrl))<p class="receipt-logo"><img src="{{ $logoUrl }}" alt="{{ $data['restaurant'] }} logo"></p>@endif
<h2 class="slip-title">{{ $data['restaurant'] }}</h2>
<p class="slip-sub">{{ $data['branch'] }}</p>
@if ($data['header'])<p class="slip-sub">{{ $data['header'] }}</p>@endif
<p class="slip-kind">
    @if ($data['kind'] === 'slip') PAYMENT SLIP — NOT A RECEIPT (UNPAID)
    @elseif ($data['refunded']) RECEIPT — REFUNDED
    @else PAID RECEIPT @endif
</p>
@if ($data['sandbox'])<p class="slip-sub">SANDBOX — not a real sale</p>@endif
<p class="slip-sub">@if ($data['table']) Table {{ $data['table'] }} · @endif{{ \Illuminate\Support\Carbon::parse($data['bill']->created_at)->timezone('Asia/Dhaka')->format('d M Y H:i') }}</p>
<p class="slip-sub">{{ \App\Domain\Pos\Billing::ORDER_TYPES[$data['order_type']] }}@if ($data['delivery_channel']) · {{ \App\Domain\Pos\Billing::DELIVERY_CHANNELS[$data['delivery_channel']] }}@endif</p>
@foreach ($data['orders'] as $order)
    <hr>
    @if ($order->collection_token)<p class="slip-sub">WOODEN COLLECTION TOKEN</p><p class="slip-token">{{ $order->collection_token }}</p>@endif
    <p class="slip-sub">Order #{{ $order->order_ref }}</p>
    <hr>
    @foreach ($data['lines']->get($order->id, []) as $line)
        @if ($line->quantity > $line->comp_quantity)<div class="row"><span>{{ $line->quantity - $line->comp_quantity }} × {{ $line->product_name }}</span><span>{{ $money(($line->quantity - $line->comp_quantity) * $line->unit_price_minor) }}</span></div>@endif
        @if ($line->comp_quantity > 0)<div class="row"><span>{{ $line->comp_quantity }} × {{ $line->product_name }} (complimentary)</span><span>{{ $money(0) }}</span></div>@endif
    @endforeach
@endforeach
<hr>
<div class="row"><span>Subtotal</span><span>{{ $money($data['totals']['subtotal_minor']) }}</span></div>
@foreach (['discount' => 'Discount', 'vat' => 'VAT', 'sd' => 'SD', 'service' => 'Service charge'] as $key => $label)
    @if ($data['totals'][$key.'_minor'] > 0)
        <div class="row"><span>{{ $label }}</span><span>{{ $key === 'discount' ? '-' : '' }}{{ $money($data['totals'][$key.'_minor']) }}</span></div>
    @endif
@endforeach
@if ($data['totals']['rounding_minor'] !== 0)
    <div class="row"><span>Rounding</span><span>{{ $data['totals']['rounding_minor'] < 0 ? '-' : '' }}{{ $money(abs($data['totals']['rounding_minor'])) }}</span></div>
@endif
<div class="row"><strong>TOTAL</strong><strong>{{ $money($data['totals']['total_minor']) }}</strong></div>
@foreach (['vat_incl' => 'VAT', 'sd_incl' => 'SD', 'service_incl' => 'Service charge'] as $key => $label)
    @if ($data['totals'][$key.'_minor'] > 0)
        <div class="row"><span>incl. {{ $label }}</span><span>{{ $money($data['totals'][$key.'_minor']) }}</span></div>
    @endif
@endforeach
@foreach ($data['payments'] as $payment)
    <div class="row"><span>{{ ucfirst($payment->kind) }} ({{ \App\Domain\Pos\Counter::METHODS[$payment->method] ?? $payment->method }})</span><span>{{ $money($payment->amount_minor) }}</span></div>
@endforeach
@if ($data['footer'])<hr><p class="slip-foot">{{ $data['footer'] }}</p>@endif
