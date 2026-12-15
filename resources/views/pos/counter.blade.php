@extends('layout')
@section('title', $tableVisit ? 'Table '.$table->code.' order' : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Add order to visit #'.$visit->id : 'New sale')))
@section('content')
    @include('pos.navigation')
    @include('kitchen.overdue', ['overdue' => $overdue, 'link' => true])
    @unless ($counter->staff->role === 'waiter')
        <div class="phone-lock" role="alert"><strong>Sales are not available on a phone screen.</strong> Please use a tablet, computer or POS terminal.</div>
    @endunless
    @include('pos.connection')
    <noscript><p>Enable JavaScript to use the live counter.</p></noscript>
    @php($payFirst = $counter->branch->pos_billing_mode === 'pay_first')
    <form id="counter-cart" @class(['sale-form' => $counter->staff->role !== 'waiter']) data-menu="{{ route('staff.pos.menu', $counter->branch) }}"
        data-mode="{{ $counter->branch->pos_billing_mode }}" data-visit="{{ $visit?->id }}"
        data-table-visit="{{ $tableVisit?->id }}" data-guest-request="{{ $guestRequest?->id }}"
        data-advances="{{ json_encode($advanceByTable, JSON_THROW_ON_ERROR) }}" data-context-table="{{ $contextTable }}"
        @if ($prefill) data-prefill="{{ json_encode($prefill, JSON_THROW_ON_ERROR) }}" @endif>
        <fieldset disabled>
            <div class="pos-shell">
                <section class="pos-menu" aria-label="Menu products">
                    <input class="pos-search" name="search" type="search" autocomplete="off" maxlength="120" placeholder="Search food items (F2)" aria-label="Search food items" autofocus>
                    <nav class="pos-cats" aria-label="Categories">
                        <select name="category" class="sr-only" tabindex="-1" aria-hidden="true"><option value="">All categories</option></select>
                        <div id="pos-categories"></div>
                    </nav>
                    <div class="product-grid" id="pos-products"></div>
                    <div class="pos-actions">
                        <button type="button" id="products-previous" class="secondary" hidden>Previous</button>
                        <button type="button" id="products-next" class="secondary" hidden>Next</button>
                        <button type="button" id="products-refresh" class="secondary">Refresh menu</button>
                    </div>
                </section>
                <section class="pos-order" aria-labelledby="cart-heading">
                    <h2 id="cart-heading" class="sr-only">Current order</h2>
                    <div class="op-tabs" role="group" aria-label="Order sections">
                        <button type="button" class="on" data-tab="details">Order details</button>
                        <button type="button" data-tab="guest">Guest info</button>
                    </div>
                    <p class="chip-note">{{ $tableVisit ? 'Table '.$table->code : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Visit #'.$visit->id : 'Counter sale')) }} · {{ $payFirst ? 'Pay First' : 'Pay Later' }}</p>
                    <div data-panel="details">
                        <div class="op-row">
                            @unless ($visit || $tableVisit || $guestRequest)
                                <label>Order type
                                    <select name="order_type">
                                        @foreach (\App\Domain\Pos\Billing::ORDER_TYPES as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                @if ($tables)
                                    <label id="table-pick">Table
                                        <select name="table_id">
                                            <option value="">No table yet</option>
                                            @foreach ($tables as $row)
                                                <option value="{{ $row->id }}">{{ $row->code }} · {{ $row->capacity }} seats{{ in_array($row->id, $busyTables) ? ' · in use' : '' }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif
                                @if ($waiters)
                                    <label>Waiter
                                        <select name="waiter_id">
                                            <option value="">No waiter</option>
                                            @foreach ($waiters as $waiter)
                                                <option value="{{ $waiter->id }}">{{ $waiter->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif
                            @endunless
                        </div>
                        <div class="op-head"><span>Food items</span><button type="button" id="cart-clear" class="link">Clear all</button></div>
                        <div id="cart-lines"><p class="empty">Tap a food item to add it.</p></div>
                        @if ($payFirst)
                            <div class="token-box">
                                <div class="token-row">
                                    <label>Token (wooden or pager) <input name="collection_token" maxlength="40" inputmode="numeric" placeholder="e.g. {{ $freeToken }}" autocomplete="off" aria-required="true" aria-describedby="token-help"></label>
                                    <label class="option"><input type="checkbox" name="additional_order" value="1"> Additional order</label>
                                </div>
                                <p id="token-help"><small>Tick Additional order only for more food for a customer who still holds a token; type that token.</small></p>
                                <p class="token-meta"><small>Free token: <button type="button" id="token-free" class="link">{{ $freeToken }}</button> · In use: <span id="token-used">{{ $tokensInUse ? implode(', ', $tokensInUse) : 'none' }}</span></small></p>
                            </div>
                        @endif
                        <details class="advance-box" id="advance-box">
                            <summary>Advance <output id="advance-amount">None</output></summary>
                            <p><small id="advance-note">A reservation advance held for the table shows here. It is taken off the bill when the bill is settled. Pick a table to see it.</small></p>
                        </details>
                        @if ($counter->can('pos.discount'))
                            <div class="op-discount">
                                <div class="op-discount-head">
                                <span class="op-label">Discount</span>
                                <label class="option scope"><input type="radio" name="discount_scope" value="full" checked> Full</label>
                                <label class="option scope"><input type="radio" name="discount_scope" value="item"> Item wise</label>
                                </div>
                                <input name="discount_value" inputmode="decimal" placeholder="0" maxlength="12" autocomplete="off" aria-label="Discount value">
                                <span class="unit-toggle" id="full-unit" role="radiogroup" aria-label="Discount type">
                                    <label><input type="radio" name="discount_unit" value="percent" checked><span>%</span></label>
                                    <label><input type="radio" name="discount_unit" value="amount"><span>Tk</span></label>
                                </span>
                            </div>
                        @endif
                        @if ($counter->can('pos.charges') && ! \App\Domain\Pos\Tax::configured($counter->staff->restaurant_id))
                            <details>
                                <summary>Charges</summary>
                                <label>VAT amount <input name="vat" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                                <label>SD amount <input name="sd" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                                <label>Service charge <input name="service" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                            </details>
                        @endif
                        <div id="cart-breakdown" class="totals"></div>
                        <p class="pos-total">Total <output id="cart-total">0.00</output></p>
                        <details class="order-notes">
                            <summary>Notes</summary>
                            <textarea name="order_note" maxlength="250" rows="2" placeholder="A note for the whole order, shown to the kitchen" aria-label="Order note"></textarea>
                        </details>
                    </div>
                    <div data-panel="guest" hidden>
                        @unless ($visit || $tableVisit || $guestRequest)
                            <fieldset id="delivery-fields" hidden>
                                <legend>Delivery</legend>
                                <label>Delivery from
                                    <select name="delivery_channel">
                                        @foreach (\App\Domain\Pos\Billing::DELIVERY_CHANNELS as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label>Customer phone <input name="delivery_phone" maxlength="25" inputmode="tel" autocomplete="off"></label>
                                <label>Delivery address <input name="delivery_address" maxlength="250" autocomplete="off"></label>
                            </fieldset>
                        @endunless
                        @if ($capture && ! $visit && ! $tableVisit)
                            @include('pos.customer-fields')
                        @endif
                        @if (! $payFirst && ! ($visit || $tableVisit))
                            <label>Visit label (optional) <input name="visit_label" maxlength="80"></label>
                        @endif
                    </div>
                    <div class="pos-bar">
                        @if ($payFirst)
                            <a href="#pay-modal" class="pay-open" id="pay-open">Pay <output id="pay-open-total">0.00</output></a>
                        @else
                            <button type="submit" class="pay-open">Send unpaid order to the kitchen</button>
                        @endif
                        <a class="back-bar" href="{{ route('staff.branches.show', $counter->branch) }}">Back</a>
                    </div>
                    @if ($payFirst)<p class="pos-foot"><small>The token and the order number are different. The order number is printed by the system; the token is the wooden or pager number you hand out.</small></p>@endif
                </section>
            </div>
            @if ($payFirst)
                <div class="modal" id="pay-modal">
                    <a class="modal-backdrop" href="#" aria-label="Close"></a>
                    <div class="modal-box pay-box" role="dialog" aria-label="Order payment">
                        <div class="modal-head"><h2>Order payment</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                        @include('pos.payment-fields')
                        <p id="pay-feedback" role="status" aria-live="polite"></p>
                        <button type="submit" class="pay-confirm">Confirm payment and order</button>
                    </div>
                </div>
            @endif
        </fieldset>
    </form>
@endsection
