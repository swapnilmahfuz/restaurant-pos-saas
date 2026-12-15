@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
@endpush
<div id="pos-connection"
    data-submit="{{ route('staff.pos.submit', $counter->branch) }}"
    data-status="{{ route('staff.pos.status', [$counter->branch, '00000000-0000-4000-8000-000000000000']) }}"
    data-quote="{{ route('staff.pos.quote', $counter->branch) }}"
    data-csrf="{{ csrf_token() }}">
    <p id="pos-feedback" role="status" aria-live="polite"></p>
    <p id="token-big" class="token-big" role="status" hidden>Token <strong></strong><small>Hand this token to the customer.</small></p>
    <div id="print-panel" class="print-panel" hidden>
        <p id="print-state" role="status" aria-live="polite"></p>
        <button id="print-receipt" type="button" class="secondary" hidden>Print money receipt</button>
        <button id="print-ticket" type="button" class="secondary" hidden>Print kitchen token</button>
    </div>
    <div id="print-sheet" class="print-sheet" aria-hidden="true"></div>
    <div class="pos-actions">
        <button id="pos-lookup" type="button" hidden>Check server status</button>
        <button id="pos-retry" type="button" hidden>Retry same request</button>
        <a id="pos-result" href="#" hidden>View confirmed bill</a>
    </div>
</div>
<script src="{{ asset('pos.js') }}?v={{ @filemtime(public_path('pos.js')) }}" defer></script>
