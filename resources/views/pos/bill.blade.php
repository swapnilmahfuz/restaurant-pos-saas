@extends('layout')
@section('title', ($bill->status === 'settled' ? 'Paid order #' : 'Order #').($orders->first()?->order_ref ?? $bill->id))
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-pay.css') }}?v={{ @filemtime(public_path('css/pos-pay.css')) }}">
@endpush
@section('content')
    @include('pos.navigation')
    @include('pos.connection')
    @php($format = \App\Domain\Pos\Money::display(...))
    <p>{{ $bill->mode === 'pay_first' ? 'Pay First' : 'Pay Later' }} · {{ ucfirst($bill->status) }} @if ($bill->visit_label) · {{ $bill->visit_label }} @endif</p>
    @if ($bill->status === 'open')
        <p>Unpaid bill</p>
        <p><a href="{{ route('staff.pos.counter', ['branch' => $counter->branch, 'bill' => $bill->id]) }}">Add another order</a></p>
    @endif
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if (\App\Domain\Receipts\Receipt::allowed($counter) && $bill->status !== 'voided')
        <section>
            <h2>{{ $bill->status === 'open' ? 'Payment slip' : 'Receipt' }}</h2>
            @if (in_array($counter->branch->receipt_mode, ['printed', 'hybrid'], true))
                <p><a href="{{ route('staff.pos.receipt', [$counter->branch, $bill->id]) }}">{{ $bill->status === 'open' ? 'Print payment slip (not a receipt)' : 'Print receipt' }}</a></p>
            @endif
            @if (in_array($counter->branch->receipt_mode, ['digital', 'hybrid'], true) && $bill->status !== 'open')
                @if ($bill->receipt_token)
                    <p>Share link: {{ \App\Domain\Receipts\Receipt::url($bill->receipt_token) }}</p>
                    <p><img src="{{ route('staff.pos.receipt.qr', [$counter->branch, $bill->id]) }}" alt="Receipt QR code" width="160" height="160"></p>
                    <form method="POST" action="{{ route('staff.pos.receipt.revoke', [$counter->branch, $bill->id]) }}">@csrf<button type="submit">Revoke link</button></form>
                @else
                    <form method="POST" action="{{ route('staff.pos.receipt.link', [$counter->branch, $bill->id]) }}">@csrf<button type="submit">Create share link and QR</button></form>
                @endif
            @endif
        </section>
    @endif
    @if ($customer || $capture)
        <section>
            <h2>Customer</h2>
            @if ($customer)
                <p>{{ $customer->anonymized_at ? 'Anonymised customer' : ($customer->name ?? 'No name') }}@if ($customer->phone) · {{ $customer->phone }}@endif</p>
            @elseif ($capture && $bill->status !== 'voided')
                <form method="POST" action="{{ route('staff.pos.customer', [$counter->branch, $bill->id]) }}">
                    @csrf
                    @include('pos.customer-fields')
                    <button type="submit">Save customer</button>
                </form>
            @endif
        </section>
    @endif
    <section>
        <h2>Amounts</h2>
        <dl class="bill-totals">
            <dt>Subtotal</dt><dd>{{ $format($totals['subtotal_minor']) }}</dd>
            <dt>Discount</dt><dd>{{ $format($totals['discount_minor']) }}</dd>
            <dt>VAT</dt><dd>{{ $format($totals['vat_minor']) }}</dd>
            <dt>SD</dt><dd>{{ $format($totals['sd_minor']) }}</dd>
            <dt>Service charge</dt><dd>{{ $format($totals['service_minor']) }}</dd>
            @foreach (['vat_incl' => 'VAT', 'sd_incl' => 'SD', 'service_incl' => 'Service charge'] as $key => $label)
                @if ($totals[$key.'_minor'] > 0)
                    <dt>{{ $label }} already in the prices</dt><dd>{{ $format($totals[$key.'_minor']) }}</dd>
                @endif
            @endforeach
            @if ($totals['rounding_minor'] !== 0)
                <dt>Rounding</dt><dd>{{ $totals['rounding_minor'] < 0 ? '-' : '' }}{{ $format(abs($totals['rounding_minor'])) }}</dd>
            @endif
            <dt>Total</dt><dd>{{ $format($bill->settled_total_minor ?? $totals['total_minor']) }}</dd>
            @if ($advanceApplied > 0)
                <dt>Reservation advance applied</dt><dd>{{ $format($advanceApplied) }}</dd>
                <dt>{{ $bill->status === 'open' ? 'Amount due now' : 'Paid now' }}</dt><dd>{{ $format($bill->status === 'open' ? $amountDue : $bill->settled_total_minor - $advanceApplied) }}</dd>
            @endif
        </dl>
        @foreach ($payments as $payment)
            <p>{{ ucfirst($payment->kind) }} · {{ $methods[$payment->method] }} · {{ $format($payment->amount_minor) }}
                @if ($payment->tendered_minor !== null && $payment->tendered_minor > $payment->amount_minor) · cash received {{ $format($payment->tendered_minor) }}, change {{ $format($payment->tendered_minor - $payment->amount_minor) }} @endif
                @if ($payment->reference) · {{ $payment->reference }} @endif · {{ $payment->created_at }}</p>
        @endforeach
        @if ($bill->status === 'open' && $orders->contains('status', 'accepted'))
            <form class="pos-operation" data-action="settle" data-bill="{{ $bill->id }}" data-amount="{{ $format($amountDue) }}">
                <fieldset disabled>
                    @include('pos.payment-fields')
                    <button type="submit" data-pay-confirm>Confirm payment and settle</button>
                </fieldset>
            </form>
        @endif
    </section>
    @foreach ($orders as $order)
        <section>
            <h2>Order #{{ $order->order_ref }} <small>{{ $order->business_date }}</small></h2>
            <p>{{ ucfirst($order->status) }} · Preparation {{ $order->preparation_status }}
                @if ($order->collection_token !== null) · Token {{ $order->collection_token }} @endif</p>
            @if ($order->note)<p>Note: {{ $order->note }}</p>@endif
            @if ($order->waiter_id)<p>Waiter: {{ $waiters[$order->waiter_id] ?? '—' }}</p>@endif
            <ul>
                @foreach ($lines->get($order->id, []) as $line)
                    <li>{{ $line->quantity }} × {{ $line->product_name }} at {{ $format($line->unit_price_minor) }}
                        @if ($line->comp_quantity > 0) · {{ $line->comp_quantity }} complimentary @endif
                        @if ($line->note) · {{ $line->note }} @endif
                        @if ($line->refunded_qty > 0) · refunded {{ $line->refunded_qty }} ({{ $format($line->refunded_minor) }}) @endif</li>
                @endforeach
            </ul>
            <p>Order total {{ $format($order->total_minor) }}</p>
            @if ($order->status === 'accepted' && $order->preparation_status === 'ready' && ! $order->delivered_at && $counter->can('orders.deliver'))
                <form method="POST" action="{{ route('staff.pos.serve', [$counter->branch, $order->id]) }}">@csrf<button type="submit">Mark delivered</button></form>
            @elseif ($order->delivered_at)
                <p>Delivered</p>
            @endif
            @if ($counter->can('pos.cancel') && $bill->status === 'open' && $order->status === 'accepted')
                @include('pos.adjustment', ['action' => 'cancel', 'orderId' => $order->id, 'label' => 'Cancel unpaid order'])
            @endif
        </section>
    @endforeach
    @if ($counter->can('pos.void') && $bill->status === 'open')
        @include('pos.adjustment', ['action' => 'void', 'orderId' => null, 'label' => 'Void unpaid bill'])
    @elseif ($counter->can('pos.refund') && $bill->status === 'settled')
        @include('pos.refund')
    @endif
@endsection
