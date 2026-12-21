{{-- Payment window body, shared by New sale and Settle bill. Styles: public/css/pos-pay.css (locked, see docs/UI_LOCK.md). --}}
@php($allMethods = $counter->methods())
<div class="payment-due"><span>Total payable</span><strong class="pay-total-out">0.00</strong><small>Includes VAT and discounts</small></div>
<fieldset class="payment-methods">
    <legend>Payment method</legend>
    @foreach ($allMethods as $code)
        <button type="button" class="tile @if ($loop->first) on @endif" data-method="{{ $code }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $methods[$code] }}</button>
    @endforeach
</fieldset>
<fieldset class="pay-rows" data-pay-method="{{ $allMethods[0] ?? 'cash' }}">
    <legend class="sr-only">Payment details</legend>
    @foreach ([1, 2, 3] as $n)
        @if ($n === 2)
            <div class="pay-quick">
                <div class="quick-cash pay-notes" role="group" aria-label="Quick cash amounts">
                    @foreach ([50, 100, 500, 1000] as $note)
                        <button type="button" data-note="{{ $note }}">{{ $note }}</button>
                    @endforeach
                </div>
                <div class="payment-change"><span class="pay-change-label">Change to return</span><strong class="pay-change-big">0.00</strong></div>
                <output class="pay-change" aria-live="polite"></output>
            </div>
            <details class="split"><summary>Split between more methods</summary>
        @endif
        <div class="pay-row @if ($n === 1) first @endif">
            <label class="f-method">Method {{ $n }}
                <select data-field="method">
                    @if ($n > 1)<option value="">Not used</option>@endif
                    @foreach ($allMethods as $code)
                        <option value="{{ $code }}">{{ $methods[$code] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="f-amount">Amount <input data-field="amount" inputmode="decimal" maxlength="12" placeholder="{{ $n === 1 ? 'Full amount' : '0.00' }}" autocomplete="off"></label>
            <label class="f-received">Received amount (BDT) <input data-field="tendered" inputmode="decimal" maxlength="12" placeholder="{{ $n === 1 ? 'Enter amount received' : 'Cash only' }}" autocomplete="off"></label>
            <label class="f-reference">Reference <input data-field="reference" maxlength="120" autocomplete="off"></label>
        </div>
        @if ($n === 3)
            </details>
        @endif
    @endforeach
</fieldset>
