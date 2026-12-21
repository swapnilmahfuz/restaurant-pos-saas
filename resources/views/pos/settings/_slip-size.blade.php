@php($b = $counter->branch)
@php($w = $b->receipt_width === 58 ? 58 : 80)
@php($sliders = [
    ['kot_item_pct', 'kitchen', 'Food items', 'Names and quantities'],
    ['kot_token_pct', 'kitchen', 'Token number', 'The big number'],
    ['kot_text_pct', 'kitchen', 'Everything else', 'Heading, order no., time, notes'],
    ['receipt_text_pct', 'receipt', 'Text', 'Items, totals, messages'],
    ['receipt_token_pct', 'receipt', 'Token number', 'Collection token'],
])
<div class="set-card" id="text-size">
    <h2>Text size on slips</h2>
    <p class="hint">Make the writing on each slip bigger or smaller. The preview beside the sliders changes while you move them. Applies to {{ $b->name }}.</p>
    <form method="POST" action="{{ route('staff.pos.slip-size', $b) }}" id="slip-size" class="ss-grid" data-width="{{ $w }}">
        @csrf
        <div class="ss-controls">
            @foreach (['kitchen' => ['Kitchen token', 'The slip the kitchen reads.', [['Extra small', [55, 60, 70]], ['Small', [80, 85, 90]], ['Normal', [100, 100, 100]], ['Large', [125, 115, 100]], ['Extra large', [150, 130, 110]]]], 'receipt' => ['Money receipt', 'The slip the customer takes.', [['Extra small', [60, 60]], ['Small', [85, 85]], ['Normal', [100, 100]], ['Large', [115, 110]], ['Extra large', [130, 125]]]]] as $kind => [$title, $sub, $presets])
                <fieldset class="ss-group" data-kind="{{ $kind }}">
                    <legend>{{ $title }}</legend><p class="hint">{{ $sub }}</p>
                    @foreach ($sliders as [$field, $for, $label, $help])
                        @if ($for === $kind)
                            <div class="ss-row">
                                <b>{{ $label }}<small>{{ $help }}</small></b>
                                <div class="ss-ctl">
                                    <button type="button" class="ss-step" data-field="{{ $field }}" data-delta="-5" aria-label="Smaller {{ $label }}">−</button>
                                    <input type="range" id="{{ $field }}" name="{{ $field }}" min="{{ \App\Domain\Pos\SlipSize::MIN }}" max="{{ \App\Domain\Pos\SlipSize::MAX }}" step="5" value="{{ \App\Domain\Pos\SlipSize::clamp($b->{$field}) }}" aria-label="{{ $title }} {{ $label }}">
                                    <button type="button" class="ss-step" data-field="{{ $field }}" data-delta="5" aria-label="Bigger {{ $label }}">+</button>
                                    <output class="ss-pct" data-for="{{ $field }}">{{ \App\Domain\Pos\SlipSize::clamp($b->{$field}) }}%</output>
                                </div>
                            </div>
                        @endif
                    @endforeach
                    <div class="ss-presets">
                        @foreach ($presets as [$name, $values])<button type="button" data-preset="{{ implode(',', $values) }}">{{ $name }}</button>@endforeach
                    </div>
                </fieldset>
            @endforeach
            <div class="ss-save"><button class="set-save">Save text sizes</button><button type="button" class="ss-reset" id="ss-reset">Reset both to normal</button></div>
        </div>
        <div class="ss-preview" aria-label="Preview">
            <div class="ss-tabs" role="tablist"><button type="button" class="on" data-tab="kitchen">Kitchen token</button><button type="button" data-tab="receipt">Money receipt</button></div>
            <div class="ss-paper">
                <div class="ss-zoom" data-slip="kitchen">
                    <article class="ticket kot kot-{{ $w }}" id="ss-kot">
                        <div class="kot-head"><span class="kot-heading">KITCHEN TOKEN</span></div>
                        <div class="kot-top"><p class="kot-token" data-long="A-1042" data-short="27">27</p><div class="kot-side"><p class="kot-type">DINE IN</p><p class="kot-time">08:15 PM</p></div></div>
                        <p class="kot-support">Order #1042 · Table T-07</p>
                        <hr class="thick">
                        <ul>
                            <li><span class="kot-qty">2 ×</span><span class="kot-item"><span data-long="Grilled Chicken Platter with Mushroom Sauce" data-short="Beef Burger">Beef Burger</span><span class="kot-note">NOTE: NO ONION</span></span></li>
                            <li><span class="kot-qty">1 ×</span><span class="kot-item">Fresh Lime Soda</span></li>
                            <li><span class="kot-qty">3 ×</span><span class="kot-item"><span data-long="Chocolate Brownie with Vanilla Ice Cream" data-short="Garlic Bread">Garlic Bread</span></span></li>
                        </ul>
                        <hr class="dash"><p class="kot-note kot-order-note">NOTE: SERVE TOGETHER</p>
                    </article>
                </div>
                <div class="ss-zoom" data-slip="receipt" hidden>
                    <div class="receipt receipt-{{ $w }}" id="ss-rec">
                        <h2 class="rc-name">Aurora Cafe &amp; Bistro</h2><p class="rc-sub">Gulshan branch</p><p class="rc-kind">PAID RECEIPT</p>
                        <section class="rc-order"><p class="rc-label">COLLECTION TOKEN</p><p class="rc-token" data-long="A-1042" data-short="27">27</p><p class="rc-type">DINE IN · TABLE T-07</p>
                            <div class="rc-meta"><span>Order #1042</span><span>21/12/2026 20:15:02</span></div><hr class="dash">
                            <div class="rc-line"><span class="rc-item">2 × <span data-long="Grilled Chicken Platter with Mushroom Sauce" data-short="Beef Burger">Beef Burger</span></span><span class="rc-amt">৳960</span></div>
                            <div class="rc-line"><span class="rc-item">1 × Fresh Lime Soda</span><span class="rc-amt">৳90</span></div>
                            <div class="rc-line"><span class="rc-item">3 × <span data-long="Chocolate Brownie with Vanilla Ice Cream" data-short="Garlic Bread">Garlic Bread</span></span><span class="rc-amt">৳540</span></div>
                        </section><hr class="dash">
                        <div class="rc-row"><span>Subtotal</span><span>৳1,590</span></div><div class="rc-row"><span>Service charge</span><span>৳80</span></div><hr class="solid">
                        <div class="rc-total"><span>TOTAL</span><span>৳1,670</span></div><div class="rc-row rc-pay"><span>Payment (CASH)</span><span>৳1,670</span></div><hr class="dash"><p class="rc-foot">Thank you! Visit again.</p>
                    </div>
                </div>
            </div>
            <label class="option"><input type="checkbox" id="ss-long"> Test with a long item name and a long token</label>
        </div>
    </form>
</div>
