@extends('layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/history.css') }}?v={{ @filemtime(public_path('css/history.css')) }}">
@endpush
@section('title', $open ? 'Unpaid bills' : 'Order History')
@section('content')
    @include('pos.navigation')
    @if (session('status'))<p role="status" class="ao-flash">{{ session('status') }}</p>@endif
    @php($money = \App\Domain\Pos\Money::display(...))
    <form id="history-form" method="GET" action="{{ route('staff.pos.history', $counter->branch) }}">
        @if ($open)<input type="hidden" name="status" value="open">@endif
        @foreach ($carry as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
    </form>
    <div class="page-head">
        <div>
            <p>{{ $open ? 'Tables where guests are still seated and the bill is not paid yet. Guests can order again and again; everything adds up here and is paid once at the end.' : 'Search order numbers or tokens.' }}</p>
        </div>
        <div class="range-controls">
            <input type="date" form="history-form" name="date" value="{{ $date }}" aria-label="Date">
            <button type="submit" form="history-form">Apply</button>
            @if ($term !== '' || $date)<a class="quiet" href="{{ route('staff.pos.history', array_filter(['branch' => $counter->branch, 'status' => $open ? 'open' : null])) }}">Clear</a>@endif
        </div>
    </div>
    <section class="history-panel">
            <div class="history-tools">
                <input type="search" form="history-form" name="q" value="{{ $term }}" maxlength="40" autocomplete="off" placeholder="Search order / token" aria-label="Search order or token">
                <select form="history-form" name="sort" aria-label="Sort orders">
                    @foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'highest' => 'Highest total', 'lowest' => 'Lowest total'] as $code => $label)
                        <option value="{{ $code }}" @selected($sort === $code)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" form="history-form" class="secondary">Search</button>
                <small>{{ $counter->staff->role === 'owner' ? 'Owner view · Historical access' : 'Staff view' }}</small>
            </div>
            <div class="table-wrap">
            <table class="history-table">
                <thead><tr><th>Order #</th><th>Token</th><th>Date &amp; time</th><th>Type</th><th>Payment</th><th class="num">Total</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                @foreach ($orders as $order)
                    @php($bill = $bills[$order->bill_id])
                    @php($paid = $payments->get($bill->id, collect())->where('kind', 'payment'))
                    @php([$label, $tone, $state] = match (true) {
                        $order->status !== 'accepted' => [strtoupper($order->status), 'danger', ''],
                        $bill->status === 'open' => ['UNPAID', 'danger', 'Pay at the bill'],
                        (bool) $order->delivered_at => ['DELIVERED', '', 'Fully Delivered'],
                        $order->preparation_status === 'ready' => ['READY', 'warning', 'Pending'],
                        default => ['PREPARING', 'warning', 'Pending'],
                    })
                    <tr>
                        <td class="order-no">{{ $order->order_ref }}</td>
                        <td class="token-cell">{{ $order->collection_token ?: '—' }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($order->created_at, 'UTC')->timezone('Asia/Dhaka')->format('d/m/Y, H:i') }}</td>
                        <td class="type-cell">{{ str_replace('_', ' ', $bill->order_type) }}</td>
                        <td class="type-cell">{{ $paid->isEmpty() ? '—' : $paid->map(fn ($p) => $methods[$p->method] ?? $p->method)->unique()->implode(', ') }}</td>
                        <td class="num">{{ $money($order->total_minor) }}</td>
                        <td><span class="badge {{ $tone }}">{{ $label }}</span>@if ($state)<span class="state">{{ $state }}</span>@endif</td>
                        <td><a class="details" href="#order-{{ $order->id }}">Details</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @if ($orders->isEmpty())<p class="history-empty">{{ $open ? 'No unpaid bills right now.' : 'No orders found.' }}</p>@endif
    </section>
    @include('pos.pages', ['pages' => $orders])

    @foreach ($orders as $order)
        @php($bill = $bills[$order->bill_id])
        @php($paid = $payments->get($bill->id, collect())->where('kind', 'payment'))
        <div class="modal" id="order-{{ $order->id }}">
            <a class="modal-backdrop" href="#" aria-label="Close"></a>
            <div class="modal-box order-box" role="dialog" aria-label="Order {{ $order->order_ref }}">
                <div class="modal-head">
                    <div><h2>Order #{{ $order->order_ref }}</h2><p class="d-sub">{{ \Illuminate\Support\Carbon::parse($order->created_at, 'UTC')->timezone('Asia/Dhaka')->format('d/m/Y, H:i') }} · {{ str_replace('_', ' ', $bill->order_type) }}</p></div>
                    <a class="modal-close" href="#" aria-label="Close">×</a>
                </div>
                <p class="d-token">Token <strong>{{ $order->collection_token ?: '—' }}</strong></p>
                <ul class="d-lines">
                    @foreach ($lines->get($order->id, []) as $line)
                        <li>{{ $line->quantity }} × {{ $line->product_name }} · {{ $money(($line->quantity - $line->comp_quantity) * $line->unit_price_minor) }}@if ($line->comp_quantity > 0) · {{ $line->comp_quantity }} complimentary @endif @if ($line->note) · {{ $line->note }}@endif</li>
                    @endforeach
                </ul>
                @if ($order->note)<p class="d-sum">Note: {{ $order->note }}</p>@endif
                <p class="d-sum">Discount {{ $money($order->discount_minor) }} · VAT {{ $money($order->vat_minor) }} · Total {{ $money($order->total_minor) }}</p>
                @foreach ($paid as $payment)
                    <p class="d-pay">{{ $methods[$payment->method] ?? $payment->method }} · {{ $money($payment->amount_minor) }}@if ($payment->tendered_minor !== null && $payment->tendered_minor > $payment->amount_minor) · Received {{ $money($payment->tendered_minor) }} · Change {{ $money($payment->tendered_minor - $payment->amount_minor) }}@endif</p>
                @endforeach
                <div class="d-actions">
                    @if (\App\Domain\Receipts\Receipt::allowed($counter) && ! in_array($bill->status, ['voided'], true))
                        <a class="details" href="{{ route('staff.pos.receipt', [$counter->branch, $bill->id]) }}">Receipt</a>
                    @endif
                    @if ($counter->branch->kitchen_output !== 'kds' && $order->status === 'accepted')
                        <a class="details" href="{{ route('staff.kitchen.ticket', [$counter->branch, $order->id]) }}">Kitchen slip</a>
                    @endif
                    @if (($counter->can('pos.void') && $bill->status === 'open') || ($counter->can('pos.refund') && $bill->status === 'settled'))
                        <a class="details danger-link" href="#void-{{ $order->id }}">{{ $bill->status === 'settled' ? 'Void / Refund' : 'Void' }}</a>
                    @endif
                    <a class="details" href="{{ route('staff.pos.bill', [$counter->branch, $bill->id]) }}">Open order</a>
                    <a class="details" href="#">Close</a>
                </div>
            </div>
        </div>
        @if (($counter->can('pos.void') && $bill->status === 'open') || ($counter->can('pos.refund') && $bill->status === 'settled'))
            @php($received = $payments->get($bill->id, collect())->where('kind', 'payment')->sum('amount_minor') - $payments->get($bill->id, collect())->where('kind', 'refund')->sum('amount_minor'))
            <div class="modal" id="void-{{ $order->id }}">
                <a class="modal-backdrop" href="#" aria-label="Close"></a>
                <form class="modal-box void-box" method="POST" action="{{ route('staff.pos.reverse', [$counter->branch, $bill->id]) }}" role="dialog" aria-label="Void order {{ $order->order_ref }}">
                    @csrf
                    <input type="hidden" name="key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="modal-head"><h2>{{ $bill->status === 'settled' ? 'Void / Refund' : 'Void' }} order #{{ $order->order_ref }}</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                    <p class="d-sub">Token {{ $order->collection_token ?: '—' }} · {{ \Illuminate\Support\Carbon::parse($order->created_at, 'UTC')->timezone('Asia/Dhaka')->format('d/m/Y, H:i') }}@if ($bill->status === 'settled') · Paid {{ $money($received) }}@else · Not paid yet @endif</p>
                    <ul class="d-lines">
                        @foreach ($lines->get($order->id, []) as $line)
                            <li><span>{{ $line->quantity }} × {{ $line->product_name }}</span><span>{{ $money(($line->quantity - $line->comp_quantity) * $line->unit_price_minor) }}</span></li>
                        @endforeach
                    </ul>
                    <p class="d-sum">Discount {{ $money($order->discount_minor) }} · VAT {{ $money($order->vat_minor) }}</p>
                    <p class="d-total"><span>Order total</span><span>{{ $money($order->total_minor) }}</span></p>
                    @if ($orders->where('bill_id', $bill->id)->count() > 1)<p class="d-sub">This bill has more than one order; voiding closes the whole bill.</p>@endif
                    @if ($voidProtected)
                        <label>Void PIN <input type="password" name="void_password" autocomplete="off" inputmode="numeric" maxlength="72" required></label>
                    @endif
                    @if ($bill->status === 'settled')
                        <label>Refundable amount <input name="amount" inputmode="decimal" maxlength="12" value="{{ $money($received) }}" required></label>
                        <p class="d-sub">From 0 up to {{ $money($received) }}. It goes back automatically (cash first).</p>
                    @else
                        <p class="d-sub">This order is unpaid, so there is nothing to refund.</p>
                    @endif
                    <div class="d-actions"><a class="details" href="#">Cancel</a><button type="submit" class="void-go">Void order</button></div>
                </form>
            </div>
        @endif
    @endforeach
@endsection
