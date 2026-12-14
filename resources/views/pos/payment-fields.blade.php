<fieldset class="pay-rows">
    <legend>Payment</legend>
    @foreach ([1, 2, 3] as $n)
        <div class="pay-row">
            <label>Method {{ $n }}
                <select data-field="method">
                    @if ($n > 1)<option value="">Not used</option>@endif
                    @foreach ($counter->methods() as $code)
                        <option value="{{ $code }}">{{ $methods[$code] }}</option>
                    @endforeach
                </select>
            </label>
            <label>Amount <input data-field="amount" inputmode="decimal" maxlength="12" placeholder="{{ $n === 1 ? 'Full amount' : '0.00' }}" autocomplete="off"></label>
            <label>Reference <input data-field="reference" maxlength="120" autocomplete="off"></label>
            <label>Cash received <input data-field="tendered" inputmode="decimal" maxlength="12" placeholder="Cash only" autocomplete="off"></label>
        </div>
    @endforeach
    <p><small>Leave the first amount blank to take the whole bill with one method. To split, enter every amount; they must add up to the bill. Change is given only from the cash part. Non-cash parts need a reference.</small></p>
    <output class="pay-change" aria-live="polite"></output>
</fieldset>
<label class="option"><input type="checkbox" name="confirmed" required> {{ $counter->staff->restaurant->tenant_type === 'production' ? 'I confirm payment was received' : 'Confirm simulated payment' }}</label>
