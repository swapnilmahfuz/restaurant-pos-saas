@extends('layout')
@section('title', $tableVisit ? 'Table '.$table->code.' order' : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Add order to visit #'.$visit->id : 'New sale')))
@section('content')
    @include('pos.navigation')
    @unless ($counter->staff->role === 'waiter')
        <div class="phone-lock" role="alert"><strong>Sales are not available on a phone screen.</strong> Please use a tablet, computer or POS terminal.</div>
    @endunless
    @include('pos.connection')
    <noscript><p>Enable JavaScript to use the live counter.</p></noscript>
    @php($payFirst = $counter->branch->pos_billing_mode === 'pay_first')
    <form id="counter-cart" @class(['sale-form' => $counter->staff->role !== 'waiter']) data-menu="{{ route('staff.pos.menu', $counter->branch) }}"
        data-mode="{{ $counter->branch->pos_billing_mode }}" data-visit="{{ $visit?->id }}"
        data-table-visit="{{ $tableVisit?->id }}" data-guest-request="{{ $guestRequest?->id }}"
        @if ($prefill) data-prefill="{{ json_encode($prefill, JSON_THROW_ON_ERROR) }}" @endif>
        <fieldset disabled>
            <div class="pos-shell">
                <section class="pos-menu" aria-label="Menu products">
                    <input class="pos-search" name="search" type="search" autocomplete="off" maxlength="120" placeholder="Search food items (F2)" aria-label="Search food items" autofocus>
                    <div class="product-grid" id="pos-products"></div>
                    <div class="pos-actions">
                        <button type="button" id="products-previous" class="secondary" hidden>Previous</button>
                        <button type="button" id="products-next" class="secondary" hidden>Next</button>
                        <button type="button" id="products-refresh" class="secondary">Refresh menu</button>
                    </div>
                </section>
                <nav class="pos-cats" aria-label="Categories">
                    <select name="category" class="sr-only" tabindex="-1" aria-hidden="true"><option value="">All categories</option></select>
                    <div id="pos-categories"></div>
                </nav>
                <section class="pos-order" aria-labelledby="cart-heading">
                    <h2 id="cart-heading">Current order
                        <small class="chip-note">{{ $tableVisit ? 'Table '.$table->code : ($guestRequest ? 'Guest request · Table '.$table->code : ($visit ? 'Visit #'.$visit->id : 'Counter sale')) }} · {{ $payFirst ? 'Pay First' : 'Pay Later' }}</small>
                    </h2>
                    @unless ($visit || $tableVisit || $guestRequest)
                        <div class="order-type" role="radiogroup" aria-label="Order type">
                            @foreach (\App\Domain\Pos\Billing::ORDER_TYPES as $code => $label)
                                <label class="type-tab"><input type="radio" name="order_type" value="{{ $code }}" @checked($loop->first)><span>{{ $label }}</span></label>
                            @endforeach
                        </div>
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
                        <fieldset id="delivery-fields" hidden>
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
                    <div id="cart-lines"><p class="empty">Tap a food item to add it.</p></div>
                    @if ($counter->can('pos.discount') || ($counter->can('pos.charges') && ! \App\Domain\Pos\Tax::configured($counter->staff->restaurant_id)))
                        <details>
                            <summary>Discount and charges</summary>
                            @if ($counter->can('pos.discount'))
                                <label>Discount amount <input name="discount" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                                <label>or discount percent (%) <input name="discount_percent" inputmode="decimal" placeholder="0" maxlength="6"></label>
                            @endif
                            @if ($counter->can('pos.charges') && ! \App\Domain\Pos\Tax::configured($counter->staff->restaurant_id))
                                <label>VAT amount <input name="vat" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                                <label>SD amount <input name="sd" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                                <label>Service charge <input name="service" inputmode="decimal" placeholder="0.00" maxlength="12"></label>
                            @endif
                        </details>
                    @endif
                    @if ($capture && ! $visit && ! $tableVisit)
                        <details><summary>Customer (optional)</summary>@include('pos.customer-fields')</details>
                    @endif
                    <div id="cart-breakdown" class="totals"></div>
                    <p class="pos-total">Total <output id="cart-total">0.00</output></p>
                    @if ($payFirst)
                        <label>Collection token (optional) <input name="collection_token" maxlength="40"></label>
                        <a href="#pay-modal" class="pay-open" id="pay-open">Pay <output id="pay-open-total">0.00</output></a>
                    @else
                        @unless ($visit || $tableVisit)
                            <label>Visit label (optional) <input name="visit_label" maxlength="80"></label>
                        @endunless
                        <button type="submit" class="pay-open">Send unpaid order to the kitchen</button>
                    @endif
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
