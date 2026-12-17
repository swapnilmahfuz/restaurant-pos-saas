@extends('layout')
@section('title', 'Cash checking · '.$date)
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
@endpush
@section('content')
    @include('reports.nav')
    @php($t = fn (int $minor) => \App\Domain\Reports\CashCheck::taka($minor))
    @php($m2 = fn (int $minor) => intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT))
    @php($closed = $report['closed'])
    <div class="cash-top">
        <form method="GET" class="filters"><input type="hidden" name="shift" value="{{ $order }}"><label>Business date <input type="date" name="date" value="{{ $date }}" max="{{ $today }}"></label><button type="submit">Open</button></form>
    </div>
    @if ($shifts)
        <div class="shift-tabs" role="group" aria-label="Shift">
            @foreach ($shifts as $shift)
                <a class="shift-tab" href="{{ route('staff.reports.cash', [$counter->branch, 'date' => $date, 'shift' => $shift['order']]) }}" @if ($shift['order'] === $order) aria-current="true" @endif>{{ $shift['name'] }} <small>{{ $shift['start'] }}–{{ $shift['end'] }}</small>@if ($shift['closed']) <span class="pill ok">closed</span>@endif</a>
            @endforeach
        </div>
    @endif
    <p class="cash-status" role="status">Sales and expenses come from the server, from the payment and expense records{{ $shifts ? ' of this shift' : '' }}. Press Save to keep your entries.</p>
    <form id="cash-form" method="POST" action="{{ route('staff.reports.cash.save', $counter->branch) }}" class="cash-page"
        data-sales="{{ $report['sales'] }}" data-advance="{{ $report['advance'] }}" data-paid="{{ $report['paid'] }}" data-tolerance="{{ $report['tolerance'] }}">
        @csrf
        <input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="shift" value="{{ $order }}"><input type="hidden" name="op" value="{{ $report['op'] ?? \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="revision" value="{{ $report['revision'] }}">
        <fieldset @disabled($closed) class="cash-fields">
            <section class="cash-card">
                <h2>Date and Starting Cash</h2>
                <p>{{ $order > 1 ? $shifts[$order - 2]['name']."'s closing cash" : "Previous closing cash" }}: <strong>{{ $t($report['previous'] ?? 0) }}</strong></p>
                <label>Starting cash <input name="starting" inputmode="decimal" value="{{ $m2($report['manual']['starting']) }}" maxlength="14"></label>
                @if (! $report['saved'] && ($report['previous'] ?? 0) > 0)<p class="note">Filled from the last count. Change it if the cashier started with a different amount.</p>@endif
            </section>
            <section class="cash-card">
                <h2>{{ $shifts ? 'Net Sales of this shift' : "Today's Net Sales" }}</h2>
                <strong class="cash-big">{{ $t($report['sales']) }}</strong>
                <p class="note">All money received after discounts, less refunds paid in this {{ $shifts ? 'shift' : 'day' }}. Voided and unpaid bills are left out.</p>
                @if ($report['advance'] !== 0)<p>Reservation advances in cash (net): <strong>{{ $t($report['advance']) }}</strong> <span class="note">· added to the drawer, not to sales</span></p>@endif
            </section>
            <section class="cash-card">
                <details open><summary>Expenses Paid {{ $shifts ? 'in this shift' : 'Today' }} (cash) — {{ $t($report['paid']) }}</summary>
                    <div class="table-wrap"><table><thead><tr><th>Expense</th><th>Type</th><th class="n">Amount paid</th></tr></thead><tbody>
                        @forelse ($report['expenses'] as $expense)
                            <tr><td>{{ $expense['name'] }}</td><td>{{ $expense['type'] }}</td><td class="n">{{ $t($expense['amount']) }}</td></tr>
                        @empty
                            <tr><td colspan="3">No cash expenses were paid.</td></tr>
                        @endforelse
                        <tr><th colspan="2">TOTAL PAID {{ $shifts ? 'IN SHIFT' : 'TODAY' }}</th><td class="n"><strong>{{ $t($report['paid']) }}</strong></td></tr>
                    </tbody></table></div>
                    <p class="note">Only expenses paid in cash leave the drawer. Expenses paid by bank, bKash or card are in Expenses but do not change the cash expected.</p>
                </details>
            </section>
            <section class="cash-card">
                <h2>Manual Adjustments</h2>
                <p class="note">Typed by you. They start at zero and are never filled from payment records. The grey note shows what the POS recorded, as a reminder only.</p>
                <div class="cash-two">
                    @foreach (['bank' => ['Bank POS', 'bank'], 'bkash' => ['bKash', 'bkash'], 'other' => ['Other Payments', 'other']] as $key => [$label, $hint])
                        <label>{{ $label }} <input name="{{ $key }}" inputmode="decimal" value="{{ $m2($report['manual'][$key]) }}" maxlength="14"><small class="hint">POS record: {{ $t($report['hints'][$hint] ?? 0) }}</small></label>
                    @endforeach
                    <label>Savings / Owner Transfer <input name="savings" inputmode="decimal" value="{{ $m2($report['manual']['savings']) }}" maxlength="14"><small class="hint">Cash taken out of the drawer</small></label>
                </div>
            </section>
            <section class="cash-card">
                <h2>Expected Cash</h2>
                <p class="formula" id="cash-breakdown"></p>
                <strong class="cash-big" id="cash-expected">{{ $t($report['expected']) }}</strong>
            </section>
            <section class="cash-card">
                <h2>Cash Drawer Counting</h2>
                <div class="cash-two den">
                    @foreach ($denominations as $value)
                        <label>৳{{ $value }} × quantity <input type="number" name="counts[{{ $value }}]" data-d="{{ $value }}" min="0" max="1000000" value="{{ $report['counts'][$value] ?: '' }}" placeholder="0"><small data-sub="{{ $value }}">৳0.00</small></label>
                    @endforeach
                    <label>Others (coins, vouchers…) <input name="others" inputmode="decimal" value="{{ $report['manual']['others'] ? $m2($report['manual']['others']) : '' }}" placeholder="0.00" maxlength="14"></label>
                </div>
                <p class="cash-row"><span>Actual Cash in Drawer</span><strong id="cash-actual">{{ $report['counted'] ? $t($report['actual']) : 'Not counted yet' }}</strong></p>
            </section>
            <section class="cash-card">
                <h2>Cash Difference</h2>
                <div class="cash-banner {{ $report['band'] }}" id="cash-diff" aria-live="polite"></div>
                <label id="why-label" @if ($report['band'] !== 'mismatch') hidden @endif>Explanation (required when the difference is more than the tolerance of {{ $t($report['tolerance']) }})
                    <textarea name="explanation" rows="2" maxlength="300">{{ old('explanation', $report['explanation']) }}</textarea></label>
                @error('explanation')<p class="err" role="alert">{{ $message }}</p>@enderror
            </section>
        </fieldset>
        @if ($errors->any() && ! $errors->has('explanation'))<ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
        @if ($closed)
            <p><span class="pill ok">Closed</span> {{ $shifts ? 'This shift' : 'This day' }} is closed and its figures are fixed. Closed {{ \Illuminate\Support\Carbon::parse($report['closed_at'], 'UTC')->timezone('Asia/Dhaka')->format('d M Y h:i A') }}.</p>
        @else
            <div class="cash-actions"><button type="submit" class="primary">Save / Update Cash Checking</button></div>
        @endif
    </form>
    @if ($closed && $counter->staff->role === 'owner')
        <form method="POST" action="{{ route('staff.reports.cash.reopen', $counter->branch) }}" class="cash-card reopen">
            @csrf
            <input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="shift" value="{{ $order }}">
            <label>Reason to reopen (owner) <input name="reason" maxlength="250" required></label>
            <button type="submit">Reopen</button>
        </form>
    @elseif ($closed)
        <p class="note">Only the owner can reopen a closed check.</p>
    @elseif ($report['saved'])
        <form method="POST" action="{{ route('staff.reports.cash.close', $counter->branch) }}" class="cash-card">
            @csrf
            <input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="shift" value="{{ $order }}">
            <p>Closing fixes the figures. Save your latest changes first, then close {{ $shifts ? 'this shift' : 'the day' }}.</p>
            <button type="submit">Close {{ $shifts ? 'this shift' : 'the day' }}</button>
        </form>
    @endif
    <script src="{{ asset('cash.js') }}?v={{ @filemtime(public_path('cash.js')) }}" defer></script>
@endsection
