@extends('layout')
@section('title', $tableVisit ? 'Table '.$table->code.' order' : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Add order to visit #'.$visit->id : 'New sale')))
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-sale.css') }}?v={{ @filemtime(public_path('css/pos-sale.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/pos-pay.css') }}?v={{ @filemtime(public_path('css/pos-pay.css')) }}">
@endpush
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
        data-mode="{{ $counter->branch->pos_billing_mode }}" @if ($counter->can('pos.complimentary')) data-comp="1" @endif data-visit="{{ $visit?->id }}"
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
                    <div class="op-title"><h2 id="cart-heading">Current Order <span class="op-count" id="cart-count-badge" hidden>0</span></h2><button type="button" id="cart-clear" class="link">Clear</button></div>
                    <p class="chip-note">{{ $tableVisit ? 'Table '.$table->code : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Visit #'.$visit->id : 'Counter sale')) }} · {{ $payFirst ? 'Pay First' : 'Pay Later' }}</p>
                    @unless ($visit || $tableVisit || $guestRequest)
                        <button type="button" id="setup-open" class="setup-strip" aria-haspopup="dialog" aria-label="Change order type, table or waiter"><span id="setup-info">New sale</span><b>Change</b></button>
                    @endunless
                    <div class="op-scroll">
                    <div>
                        <div id="cart-lines"><p class="empty">Tap a food item to add it.</p></div>
                        <p class="advance-chip" id="advance-box" hidden>Reservation advance held <output id="advance-amount"></output><span id="advance-note" class="sr-only"></span></p>
                    </div>
                    </div>
                    <div id="op-split" class="op-split" role="separator" aria-orientation="horizontal" tabindex="0" aria-label="Resize the order list. Drag, or use the up and down arrow keys. Double-click to reset." title="Drag to make the order list taller or shorter"><span></span></div>
                    <div class="op-sum" id="op-sum">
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
                        <label class="order-notes">Kitchen note for the whole order (optional)
                            <textarea name="order_note" maxlength="250" rows="1" placeholder="Shown to the kitchen on the token"></textarea>
                        </label>
                        <div id="cart-breakdown" class="totals"></div>
                    </div>
                    <div class="pos-bar">
                        <p class="pos-total">Total <output id="cart-total">0.00</output></p>
                        <a class="cart-jump" href="#cart-heading">Order <output id="cart-count">0</output></a>
                        @if ($payFirst)
                            <a href="#pay-modal" class="pay-open" id="pay-open">Pay <output id="pay-open-total">0.00</output> →</a>
                        @else
                            <button type="submit" class="pay-open">Send unpaid order to the kitchen</button>
                        @endif
                        <a class="back-bar" href="{{ route('staff.branches.show', $counter->branch) }}">Back</a>
                    </div>
                </section>
            </div>
            @if ($payFirst)
                <div class="modal" id="pay-modal">
                    <a class="modal-backdrop" href="#" aria-label="Close"></a>
                    <div class="modal-box pay-box" role="dialog" aria-labelledby="pay-title">
                        <div class="modal-head"><div><h2 id="pay-title">Order Payment</h2><small>Review payment, then print both slips</small></div><a class="modal-close" href="#" aria-label="Close payment">×</a></div>
                            <div class="token-box">
                                <div class="token-row">
                                    <label><span class="token-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9a2 2 0 0 0 0 6v3h18v-3a2 2 0 0 1 0-6V6H3zM13 6v12"/></svg>Token <small>(optional)</small></span> <input name="collection_token" maxlength="40" inputmode="numeric" placeholder="Leave empty for no token" autocomplete="off"></label>
                                    <span class="option"><label><input type="checkbox" name="additional_order" value="1"> Additional order</label>
                                        <button type="button" class="info" aria-describedby="additional-tip" aria-label="What is an additional order?">i</button>
                                        <span id="additional-tip" class="tip" role="tooltip">More food for a customer who still holds a token. Type that same token.</span></span>
                                </div>
                                <p class="token-meta"><small>Free token: <button type="button" id="token-free" class="link">{{ $freeToken }}</button> · In use: <span id="token-used">{{ $tokensInUse ? implode(', ', $tokensInUse) : 'none' }}</span></small></p>
                            </div>
                        @if ($capture && ! $visit && ! $tableVisit)
                            @include('pos.customer-fields')
                        @endif
                        @include('pos.payment-fields')
                        <p id="pay-feedback" role="status" aria-live="polite"></p>
                        <div class="payment-actions">
                            <a href="#" class="quiet payment-cancel">Cancel</a>
                            <button type="submit" class="pay-confirm">Confirm &amp; Print Receipt</button>
                        </div>
                    </div>
                </div>
            @endif
            @unless ($visit || $tableVisit || $guestRequest)
                <dialog id="setup-dialog" class="setup-dialog" aria-labelledby="setup-title">
                    <button type="button" id="setup-close" class="modal-close setup-close" aria-label="Close">&times;</button>
                    <h2 id="setup-title">New sale</h2>
                        <div class="setup-fields">
                            @unless ($visit || $tableVisit || $guestRequest)
                                <div class="type-chips" role="group" aria-label="Order type">
                                    @foreach (['dine_in' => '<path d="M4 3v8a2 2 0 0 0 2 2v8M8 3v8M6 3v8M16 21V3c-2 1-3 4-3 8h3"/>', 'takeaway' => '<path d="M5 8h14l-1 12H6zM9 8a3 3 0 0 1 6 0"/>', 'delivery' => '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7M7 19a1.5 1.5 0 1 0 0-.01M17 19a1.5 1.5 0 1 0 0-.01"/>'] as $code => $path)
                                        <button type="button" class="type-chip" data-type="{{ $code }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $path !!}</svg>{{ \App\Domain\Pos\Billing::ORDER_TYPES[$code] }}</button>
                                    @endforeach
                                </div>
                                <label class="sr-only">Order type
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
                                                <option value="{{ $waiter->id }}" @selected($counter->staff->id === $waiter->id)>{{ $waiter->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif
                            @endunless
                        </div>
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
                    @if (! $payFirst)
                        @if ($capture)
                            @include('pos.customer-fields')
                        @endif
                        <label>Visit label (optional) <input name="visit_label" maxlength="80"></label>
                    @endif
                    <button type="button" id="setup-start" class="primary setup-start">Start</button>
                </dialog>
            @endunless
        </fieldset>
    </form>
@endsection
