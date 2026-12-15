<details>
    <summary>{{ $label }}</summary>
    <form class="pos-operation" data-action="{{ $action }}" data-bill="{{ $bill->id }}" data-order="{{ $orderId }}">
        <fieldset disabled>
            @if ($action !== 'refund')
                <fieldset>
                    <legend>If the kitchen already started this food</legend>
                    <label class="option"><input type="checkbox" name="kitchen_started"> I know the kitchen already started it</label>
                    <label>Stock
                        <select name="stock"><option value="">Not needed</option><option value="return">Put the stock back</option><option value="waste">Food was wasted, keep stock used</option></select>
                    </label>
                </fieldset>
            @endif
            <label>Reason <input name="reason" required maxlength="250"></label>
            @if ($voidProtected ?? false)
                <label>Void password <input type="password" name="void_password" autocomplete="off" required maxlength="72"></label>
            @endif
            @if ($action === 'refund')
                <label>Refund transaction reference <input name="reference" maxlength="120"></label>
                <label class="option"><input type="checkbox" name="confirmed" required>
                    {{ $bill->simulated ? 'Confirm simulated refund' : 'I confirm the full amount was returned' }}
                </label>
            @endif
            <button type="submit">{{ $label }}</button>
        </fieldset>
    </form>
</details>
