<details>
    <summary>Refund dishes</summary>
    <form class="pos-operation" data-action="refund" data-bill="{{ $bill->id }}">
        <fieldset disabled>
            <p>Pick how many of each dish to give back, or refund everything that is left. A dish's refund is its price, less its share of any discount, plus its share of tax added on top.</p>
            @foreach ($orders->where('status', 'accepted') as $order)
                @foreach ($lines->get($order->id, []) as $line)
                    @if ($line->refunded_qty < $line->quantity)
                        <label>{{ $line->product_name }} (order #{{ $order->day_number }}, {{ $line->quantity - $line->refunded_qty }} left)
                            <input type="number" min="0" max="{{ $line->quantity - $line->refunded_qty }}" value="0" data-refund-line="{{ $line->id }}">
                        </label>
                    @endif
                @endforeach
            @endforeach
            <label class="option"><input type="checkbox" name="everything"> Refund everything that is left</label>
            <label>Give the money back by
                <select name="method">
                    <option value="">Automatically (cash first, then the others)</option>
                    @foreach ($paidWith as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach
                </select>
            </label>
            <label>Amount to give back (blank = the suggested amount: price, less discount share, plus tax) <input name="amount" inputmode="decimal" maxlength="12"></label>
            <p><small>You may give back less than the suggested amount, never more.</small></p>
            <fieldset>
                <legend>If the kitchen already started this food</legend>
                <label class="option"><input type="checkbox" name="kitchen_started"> I know the kitchen already started it</label>
                <label>Stock
                    <select name="stock"><option value="">Not needed</option><option value="return">Put the stock back</option><option value="waste">Food was wasted, keep stock used</option></select>
                </label>
            </fieldset>
            <label>Reason <input name="reason" required maxlength="250"></label>
            @if ($voidProtected ?? false)
                <label>Void password <input type="password" name="void_password" autocomplete="off" required maxlength="72"></label>
            @endif
            <label>Refund transaction reference (non-cash) <input name="reference" maxlength="120"></label>
            <label class="option"><input type="checkbox" name="confirmed" required>
                {{ $bill->simulated ? 'Confirm simulated refund' : 'I confirm this amount was returned' }}
            </label>
            <button type="submit">Record refund</button>
        </fieldset>
    </form>
</details>
