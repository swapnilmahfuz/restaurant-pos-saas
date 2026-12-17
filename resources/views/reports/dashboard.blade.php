@extends('layout')
@section('title', 'Sales · '.($all ? 'all branches' : $counter->branch->name))
@push('head')
    <link rel="stylesheet" href="{{ asset('css/dashboard.css') }}?v={{ @filemtime(public_path('css/dashboard.css')) }}">
    <script src="{{ asset('dashboard.js') }}?v={{ @filemtime(public_path('dashboard.js')) }}" defer></script>
@endpush
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <section class="toolbar">
        @include('reports.filter')
        @if ($counter->can('reports.export'))
            <div class="export-box">
                <a class="button" href="{{ route('staff.reports.download', ['branch' => $counter->branch, 'type' => 'summary', 'from' => $from, 'to' => $to] + ($all ? ['all' => 1] : [])) }}">Excel: these dates</a>
                <form method="GET" action="{{ route('staff.reports.download', ['branch' => $counter->branch, 'type' => 'summary']) }}" class="filters">
                    @if ($all)<input type="hidden" name="all" value="1">@endif
                    <label>Month <input type="month" name="month" value="{{ substr($to, 0, 7) }}" required></label>
                    <button type="submit">Excel: whole month</button>
                </form>
            </div>
        @endif
    </section>
    <p>Showing <strong>{{ $label }}</strong> ({{ $from }} to {{ $to }}, Asia/Dhaka). Sales count when a bill is paid; voids are excluded; refunds count on the day they are recorded.</p>
    @php($ic = fn (string $d) => new \Illuminate\Support\HtmlString('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$d.'</svg>'))
    <div class="dx-kpis">
        <section class="dx-card"><span class="dx-ico">{{ $ic('<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>') }}</span><strong>{{ $m($summary['gross']) }}</strong><small>Settled sales</small></section>
        <section class="dx-card"><span class="dx-ico">{{ $ic('<path d="M5 4h14v16H5zM9 9h6M9 13h6"/>') }}</span><strong>{{ $summary['orders'] }}</strong><small>Orders</small></section>
        <section class="dx-card"><span class="dx-ico">{{ $ic('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>') }}</span><strong>{{ $status['preparing'] + $status['ready'] }}</strong><small>Active: preparing / ready</small></section>
        <section class="dx-card"><span class="dx-ico">{{ $ic('<path d="M5 12l5 5 9-10"/>') }}</span><strong>{{ $status['delivered'] }}</strong><small>Delivered orders</small></section>
    </div>

    <div class="dx-two">
        <section class="dx-panel">
            <h2>Payment Breakdown</h2>
            @php($names = \App\Domain\Pos\Counter::METHODS)
            @php($paidTotal = max(1, array_sum(array_column($methods, 'amount'))))
            <div class="dx-pay">
                @foreach (array_unique(array_merge($counter->methods(), array_keys($methods))) as $code)
                    <div><strong>{{ $names[$code] ?? ucfirst($code) }}</strong><progress max="{{ $paidTotal }}" value="{{ $methods[$code]['amount'] ?? 0 }}" aria-label="{{ $names[$code] ?? ucfirst($code) }} share"></progress><b>{{ $m($methods[$code]['amount'] ?? 0) }}<small>{{ $methods[$code]['orders'] ?? 0 }} orders</small></b></div>
                @endforeach
            </div>
        </section>
        <section class="dx-panel">
            <h2>Order Status</h2>
            <div class="dx-status">
                <p>Preparing<b>{{ $status['preparing'] }}</b></p>
                <p>Ready<b>{{ $status['ready'] }}</b></p>
                <p>Delivered<b>{{ $status['delivered'] }}</b></p>
            </div>
            <small>Orders placed in this period</small>
        </section>
    </div>

    <section class="dx-panel">
        <h2>Total Sales</h2>
        <small>Hourly sales after discounts · Dhaka time · voids excluded</small>
        <svg class="dx-hourly" id="dx-hourly" role="slider" tabindex="0" aria-label="Hourly sales" aria-valuemin="0" aria-valuemax="23" data-hours="{{ json_encode(array_values($summary['hours'])) }}"></svg>
        <table class="dx-sr">
            <caption>Sales by hour</caption>
            @foreach ($summary['hours'] as $hour => $amount)
                @if ($amount > 0)<tr><th>{{ sprintf('%02d:00–%02d:59', $hour, $hour) }}</th><td>{{ $m($amount) }}</td></tr>@endif
            @endforeach
        </table>
    </section>

    <section class="dx-panel">
        <h2>Top Selling Items</h2>
        <small>Ranked by quantity, then sales · Qty includes free units · Comp. = free units · Sales use paid units only, before order discounts</small>
        <div class="dx-table-wrap">
            <table class="dx-ranked">
                <thead><tr><th>Food Item</th><th>Category</th><th>Qty</th><th>Comp.</th><th>Sales</th></tr></thead>
                <tbody>
                    @forelse ($summary['top'] as $item)
                        <tr>
                            <td><span class="dx-thumb" aria-hidden="true">{{ mb_strtoupper(mb_substr($item['name'], 0, 1)) }}</span><span class="dx-name">{{ $item['name'] }}@if ($item['deleted']) <small>(deleted item)</small>@endif</span><span class="dx-mobile-cat">{{ $item['category'] ?? '' }}</span></td>
                            <td>{{ $item['category'] ?? '—' }}</td>
                            <td>{{ $item['quantity'] }} sold</td>
                            <td>{{ $item['comp'] }}</td>
                            <td>{{ $m($item['amount']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="dx-empty">No sales in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="dx-foot"><a href="{{ route('staff.pos.history', $counter->branch) }}">Recent orders are in Order history →</a></p>
    </section>

    <section class="dx-details" aria-labelledby="dx-details-title">
        <h2 id="dx-details-title">Sales details</h2>
        <p class="dx-sub">Settled sales for this period.</p>
        <div class="dx-sum">
            <div class="dx-stat on"><span>Net sales after refunds</span>{{ $ic('<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>') }}<b>{{ $m($summary['net']) }}</b></div>
            <div class="dx-stat"><span>Refunds</span>{{ $ic('<path d="M9 14L4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3"/>') }}<b>{{ $m($summary['refunds']) }}</b></div>
            <div class="dx-stat"><span>Average order</span>{{ $ic('<path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/>') }}<b>{{ $m($summary['average']) }}</b></div>
            <div class="dx-stat"><span>Items sold</span>{{ $ic('<path d="M6 6h15l-1.6 8H7.6L6 3H3M9 20h.01M18 20h.01"/>') }}<b>{{ $summary['items'] }}</b></div>
        </div>
        <div class="dx-lower">
            <section class="dx-panel">
                <h3>{{ $ic('<path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6"/>') }} Settled sales breakdown</h3>
                <dl class="dx-rows">
                    <div><dt>Subtotal</dt><dd>{{ $m($summary['subtotal']) }}</dd></div>
                    <div><dt>VAT</dt><dd>{{ $m($summary['vat']) }}</dd></div>
                    <div><dt>SD</dt><dd>{{ $m($summary['sd']) }}</dd></div>
                    <div><dt>Service</dt><dd>{{ $m($summary['service']) }}</dd></div>
                    <div><dt>Discount</dt><dd>{{ $m($summary['discount']) }}</dd></div>
                    <div><dt>Rounding</dt><dd>{{ $m($summary['rounding']) }}</dd></div>
                </dl>
                <p class="dx-note">Sub total is before discount and taxes. VAT, SD and service include amounts that were already inside the item prices.</p>
            </section>
            <section class="dx-panel">
                @php($icons = ['takeaway' => '<path d="M5 8h14l-1 12H6zM9 8a3 3 0 0 1 6 0"/>', 'dine_in' => '<path d="M4 3v8a2 2 0 0 0 2 2v8M8 3v8M6 3v8M16 21V3c-2 1-3 4-3 8h3"/>', 'delivery' => '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7M7 19a1.5 1.5 0 1 0 0-.01M17 19a1.5 1.5 0 1 0 0-.01"/>'])
                @php($kinds = collect(\App\Domain\Pos\Billing::ORDER_TYPES)->map(fn ($label, $code) => ['code' => $code, 'label' => $label, 'orders' => (int) ($types[$code]['orders'] ?? 0), 'amount' => (int) ($types[$code]['amount'] ?? 0)])->sortByDesc('amount')->values())
                @php($typeTotal = $kinds->sum('amount'))
                <h3>{{ $ic('<path d="M5 8h14l-1 12H6zM9 8a3 3 0 0 1 6 0"/>') }} Sales by order type</h3>
                @if ($typeTotal > 0)
                    <div class="dx-bar" role="img" aria-label="Share of settled sales by order type">
                        @foreach ($kinds->where('amount', '>', 0)->values() as $i => $kind)
                            <span class="seg c{{ $i }}" data-grow="{{ $kind['amount'] }}">{{ round(100 * $kind['amount'] / $typeTotal) }}%</span>
                        @endforeach
                    </div>
                @else
                    <div class="dx-bar empty" role="img" aria-label="No settled sales"><span class="seg">No settled sales in this period</span></div>
                @endif
                <ul class="dx-types">
                    @foreach ($kinds as $i => $kind)
                        <li>
                            <i class="dot c{{ $kind['amount'] > 0 ? $kinds->where('amount', '>', 0)->values()->search(fn ($k) => $k['code'] === $kind['code']) : 2 }}"></i>
                            <span class="dx-ico">{{ $ic($icons[$kind['code']]) }}</span>
                            <span class="dx-type"><b>{{ $kind['label'] }}</b><small>{{ $kind['orders'] }} {{ $kind['orders'] === 1 ? 'order' : 'orders' }}</small>
                                @if ($kind['code'] === 'delivery')
                                    @foreach (\App\Domain\Pos\Billing::DELIVERY_CHANNELS as $code => $label)
                                        @if (isset($channels[$code]))<small class="dx-chan">{{ $label }} · {{ $channels[$code]['orders'] }} · {{ $m($channels[$code]['amount']) }}</small>@endif
                                    @endforeach
                                @endif
                            </span>
                            <strong>{{ $m($kind['amount']) }}</strong>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>
    </section>
@endsection
