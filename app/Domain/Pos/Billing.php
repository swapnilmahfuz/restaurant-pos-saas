<?php

namespace App\Domain\Pos;

use App\Domain\Crm\Customers;
use App\Domain\Inventory\Consumption;
use App\Domain\Kitchen\Tickets;
use App\Domain\Reservations\Bookings;
use App\Domain\Tables\Floor;
use App\Models\PosBill;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Billing
{
    public const ORDER_TYPES = ['dine_in' => 'Dine In', 'takeaway' => 'Takeaway', 'delivery' => 'Delivery'];

    /** Where a delivery order came from. The owner has not asked for an editable list yet, so the choices are fixed. */
    public const DELIVERY_CHANNELS = ['own' => 'Own delivery', 'foodpanda' => 'Foodpanda', 'pathao' => 'Pathao Food', 'hungrynaki' => 'HungryNaki', 'other' => 'Other app or phone', 'home' => 'Home delivery'];

    public function execute(Counter $counter, array $input): int
    {
        $key = strtolower($input['key']);
        unset($input['key']);
        $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));

        return $counter->locked(function (Counter $counter) use ($key, $input, $fingerprint) {
            $previous = $counter->rows('pos_requests')->where('request_key', $key)->first();
            if ($previous) {
                abort_unless((int) $previous->staff_id === $counter->staff->id && hash_equals($previous->fingerprint, $fingerprint), 409, 'This request key was already used for another operation.');

                return (int) $previous->bill_id;
            }

            $bill = match ($input['action']) {
                'order' => $this->order($counter, $input),
                'settle' => $this->settle($counter, $input),
                'cancel', 'void', 'refund', 'reverse' => $this->adjust($counter, $input),
            };
            DB::table('pos_requests')->insert($counter->scope() + [
                'request_key' => $key, 'fingerprint' => $fingerprint, 'bill_id' => $bill,
                'staff_id' => $counter->staff->id, 'created_at' => now(),
            ]);

            return $bill;
        });
    }

    public function bill(Counter $counter, int|string $id): PosBill
    {
        return PosBill::query()->where($counter->scope())->findOrFail($id);
    }

    public function totals(Counter $counter, int $bill): array
    {
        $columns = ['subtotal', 'discount', 'vat', 'sd', 'service', 'rounding', 'total', 'vat_incl', 'sd_incl', 'service_incl'];
        $select = implode(', ', array_map(fn ($column) => "COALESCE(SUM({$column}_minor), 0) as {$column}_minor", $columns));

        return array_map('intval', (array) $counter->rows('pos_orders')
            ->where('bill_id', $bill)->whereIn('status', ['accepted', 'refunded'])->selectRaw($select)->first());
    }

    private function order(Counter $counter, array $input): int
    {
        // A home delivery request accepted from its popup is always a Pay Later order: the customer pays the rider (cash on delivery).
        $home = null;
        if (isset($input['home_delivery_id'])) {
            abort_unless($counter->can('delivery.requests'), 403);
            $home = $counter->rows('delivery_requests')->where('id', $input['home_delivery_id'])->lockForUpdate()->firstOrFail();
            abort_unless($home->status === 'pending', 409, 'This request was already decided.');
        }
        $mode = $home ? 'pay_later' : $counter->branch->pos_billing_mode;
        abort_unless($input['mode'] === $mode, 409, 'The branch billing mode changed. Reload the counter.');
        $bill = isset($input['bill_id']) ? $this->bill($counter, $input['bill_id']) : null;
        abort_if($bill && ($bill->status !== 'open' || $bill->mode !== 'pay_later' || $mode !== 'pay_later'), 409, 'This visit is no longer open.');

        $type = $home ? 'delivery' : ($bill ? $bill->order_type : ($input['order_type'] ?? 'dine_in'));
        abort_unless(array_key_exists($type, self::ORDER_TYPES), 422, 'Choose Dine In, Takeaway or Delivery.');
        $delivery = ['delivery_channel' => null, 'delivery_phone' => null, 'delivery_address' => null];
        if ($home) {
            $delivery = ['delivery_channel' => 'home', 'delivery_phone' => $home->phone, 'delivery_address' => $home->address];
        } elseif ($type === 'delivery' && ! $bill) {
            $delivery = ['delivery_channel' => $input['delivery_channel'] ?? null, 'delivery_phone' => trim((string) ($input['delivery_phone'] ?? '')), 'delivery_address' => trim((string) ($input['delivery_address'] ?? ''))];
            if (! array_key_exists((string) $delivery['delivery_channel'], self::DELIVERY_CHANNELS) || $delivery['delivery_channel'] === 'home' || $delivery['delivery_phone'] === '' || $delivery['delivery_address'] === '') {
                throw ValidationException::withMessages(['delivery' => 'Delivery orders need the channel, the customer phone and the address.']);
            }
        }
        $tableId = null;
        if (isset($input['table_id']) && ! isset($input['table_visit_id']) && ! isset($input['guest_request_id'])) {
            // Dine In at the counter: the cashier picks the table in the order window.
            abort_unless($type === 'dine_in' && ! $bill && $counter->staff->role !== 'waiter' && Floor::hasModule($counter), 422, 'A table can only be picked for a new Dine In order.');
            $picked = $counter->rows('dining_tables')->where('id', $input['table_id'])->where('is_active', true)->first();
            abort_unless($picked, 422, 'Choose an active table of this branch.');
            $tableId = (int) $picked->id;
            if ($mode === 'pay_later') {
                $open = $counter->rows('table_visits')->where('table_id', $picked->id)->where('status', 'open')->lockForUpdate()->value('id');
                $input['table_visit_id'] = $open ?? Floor::openVisit($counter, (int) $picked->id, null);
                $tableId = null;
            }
        }

        // Table service: a visit and/or a guest request. Waiters may only order for tables they serve, and never without a table.
        $visit = null;
        $request = null;
        if (isset($input['guest_request_id'])) {
            abort_unless($counter->can('tables.requests'), 403);
            $request = $counter->rows('guest_requests')->where('id', $input['guest_request_id'])->lockForUpdate()->firstOrFail();
            abort_unless($request->status === 'pending', 409, 'This request was already decided.');
            abort_if($request->verified_by === null, 409, 'Confirm that you checked the guests at the table first.');
            abort_unless($counter->rows('dining_tables')->where('id', $request->table_id)->where('is_active', true)->exists(), 409, 'This table is not active.');
            $tableId = (int) $request->table_id;
            $requested = $counter->rows('guest_request_lines')->where('request_id', $request->id)->pluck('quantity', 'product_id')->all();
            $submitted = [];
            foreach ($input['lines'] as $line) {
                $submitted[$line['product_id']] = ($submitted[$line['product_id']] ?? 0) + (int) $line['quantity'];
            }
            ksort($requested);
            ksort($submitted);
            abort_unless($requested == $submitted, 409, 'The items do not match the guest request.');
        }
        if (isset($input['table_visit_id'])) {
            abort_unless($mode === 'pay_later', 409, 'Table visits need the Pay Later billing mode.');
            $visit = $counter->rows('table_visits')->where('id', $input['table_visit_id'])->lockForUpdate()->firstOrFail();
            abort_unless($visit->status === 'open', 409, 'This table visit is closed.');
            abort_if($request && (int) $request->table_id !== (int) $visit->table_id, 409, 'The request belongs to another table.');
            $tableId = (int) $visit->table_id;
            $bill = $counter->rows('pos_bills')->where('table_visit_id', $visit->id)->lockForUpdate()->first();
            $bill = $bill ? $this->bill($counter, $bill->id) : null;
            abort_if($bill && $bill->status !== 'open', 409, 'The bill of this table visit is no longer open.');
        }
        // The waiter shown in the order window: an active waiter of this branch. A waiter taking the order is the waiter.
        $waiter = $counter->staff->role === 'waiter' ? $counter->staff->id : (isset($input['waiter_id']) ? (int) $input['waiter_id'] : null);
        if ($waiter !== null) {
            $eligible = Staff::query()->where('restaurant_id', $counter->staff->restaurant_id)->where('role', 'waiter')->where('is_active', true)
                ->whereHas('branches', fn ($branches) => $branches->whereKey($counter->branch->id)->where('branches.is_active', true)->where('branches.approval_status', 'approved'))
                ->whereKey($waiter)->exists();
            abort_unless($eligible, 422, 'Choose an active waiter assigned to this branch.');
        }
        if ($visit || $request) {
            abort_unless($counter->can('tables.order'), 403, 'You are not allowed to take table orders.');
            abort_unless($type === 'dine_in', 422, 'Table orders are Dine In.');
        }
        if ($counter->staff->role === 'waiter') {
            abort_unless($visit && (int) $visit->waiter_id === $counter->staff->id, 403, 'You can only take orders for tables assigned to you.');
        }
        if ($mode === 'pay_first') {
            abort_unless($counter->can('pos.settle'), 403, 'You are not allowed to take payments.');
        }

        if ($home) {
            $input['home_charge'] = (int) $home->delivery_charge_minor;
        } else {
            unset($input['home_delivery_id'], $input['home_charge_product'], $input['home_charge']);
        }
        [$snapshots, $amounts, $included, $subtotal] = $this->pricing($counter, $input['lines'], $input, true);
        abort_if($amounts['discount_minor'] > 0 && ! $counter->can('pos.discount'), 403, 'You are not allowed to give discounts.');
        [$total, $rounding] = $this->rounded($counter, array_sum($amounts) - 2 * $amounts['discount_minor']);
        abort_unless($total === Money::minor($input['expected_total']), 409, 'The order total changed. Review the amount before confirming.');
        $previousTotal = $bill ? $this->totals($counter, $bill->id)['total_minor'] : 0;
        abort_if($previousTotal + $total > Money::MAX_MINOR, 422, 'This addition would exceed the maximum bill amount.');
        $payments = $mode === 'pay_first' ? $this->payments($counter, $input, $total) : [];
        $free = array_sum(array_column($snapshots, 'comp_quantity'));

        // Optional customer: typed at the counter, noted on the table visit, or sent by the guest. Never required, never blocks the sale.
        $customer = null;
        if ($bill && $bill->customer_id !== null) {
            // the bill already has a customer; later entries do not replace it
        } elseif ($request && filled($request->customer_name.$request->customer_phone) && Customers::enabled($counter->staff->restaurant_id, $counter->branch->id)) {
            $customer = Customers::upsert($counter->staff->restaurant_id, $counter->branch->id, $counter->staff->id, $request->customer_name, $request->customer_phone, (bool) $request->marketing_consent, 'guest');
        } elseif (Customers::given($input) && Customers::canCapture($counter)) {
            $customer = Customers::capture($counter, $input, 'counter');
        } elseif ($visit?->customer_id) {
            $customer = (int) $visit->customer_id;
        }

        $bill ??= PosBill::create($counter->scope() + [
            'mode' => $mode, 'status' => 'open',
            'simulated' => $counter->staff->restaurant->tenant_type !== 'production', 'order_type' => $type,
        ] + $delivery + [
            'visit_label' => $mode === 'pay_later' ? ($input['visit_label'] ?? null) : null,
            'table_visit_id' => $visit?->id, 'customer_id' => $customer,
        ]);
        if ($customer && $bill->customer_id === null) {
            Customers::linkBill($counter, $bill->id, $customer);
        }

        // Pay First: the physical token (pager or token) given to the customer, for tracking the order until handover.
        // It is optional: left blank, the order has no token and the slips show the order number. A token still with another
        // order cannot be given out again, and the message names the lowest free token.
        $token = null;
        if ($mode === 'pay_first') {
            $token = trim((string) ($input['collection_token'] ?? ''));
            $additional = (bool) ($input['additional_order'] ?? false);
            if ($token === '') {
                if ($additional) {
                    throw ValidationException::withMessages(['token' => 'Type the token the customer still holds, or untick "Additional order".']);
                }
                $token = null;
            } else {
                $busy = $counter->rows('pos_orders')->where('status', 'accepted')->whereNull('delivered_at')->whereRaw('LOWER(collection_token) = ?', [mb_strtolower($token)])->exists();
                if ($busy && ! $additional) {
                    $free = Tickets::freeToken(Tickets::tokensInUse($counter));
                    throw ValidationException::withMessages(['token' => 'Token '.$token.' is still with another order. Use free token '.$free.', or tick "Additional order" if this is more food for the same customer.']);
                }
                if (! $busy && $additional) {
                    throw ValidationException::withMessages(['token' => 'No active order has token '.$token.'. Untick "Additional order", or type the token of the customer\'s earlier order.']);
                }
            }
        }

        [$businessDate, $dayNumber] = $counter->nextOrderNumber();
        $order = DB::table('pos_orders')->insertGetId($counter->scope() + $amounts + $included + [
            'bill_id' => $bill->id, 'number' => (string) Str::ulid(), 'order_ref' => $counter->newOrderRef(),
            'business_date' => $businessDate, 'day_number' => $dayNumber,
            'collection_token' => $token,
            'status' => 'accepted', 'preparation_status' => 'queued',
            'table_id' => $tableId, 'guest_request_id' => $request?->id,
            'staff_id' => $counter->staff->id, 'total_minor' => $total, 'rounding_minor' => $rounding,
            'waiter_id' => $waiter, 'note' => $home ? ($home->note ? Str::limit('Customer '.$home->name.' | '.$home->note, 250, '') : Str::limit('Customer '.$home->name, 250, '')) : (filled($input['order_note'] ?? null) ? trim($input['order_note']) : null),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($snapshots as $i => $line) {
            $lineId = DB::table('pos_order_lines')->insertGetId($counter->scope() + ['order_id' => $order] + $line);
            if ($line['comp_quantity'] > 0) {
                // the private reason is kept apart from the line; only the owner can read it, and it never reaches audit, receipts or reports
                DB::table('pos_line_complimentary')->insert($counter->scope() + [
                    'order_line_id' => $lineId, 'quantity' => $line['comp_quantity'], 'reason' => trim($input['lines'][$i]['comp_reason']),
                    'staff_id' => $counter->staff->id, 'created_at' => now(),
                ]);
            }
        }
        if ($free > 0) {
            $counter->audit('complimentary.given', ['bill_id' => $bill->id, 'order_id' => $order, 'free_units' => $free, 'lines' => count(array_filter(array_column($snapshots, 'comp_quantity')))]);
        }

        if ($waiter !== null && $visit && $visit->waiter_id === null && $counter->staff->role !== 'waiter' && $counter->can('tables.visits')) {
            Floor::assignWaiter($counter, (int) $visit->id, $waiter);   // the table visit follows the waiter chosen on its first order
        }
        if ($amounts['discount_minor'] > 0) {
            $counter->audit('discount.applied', ['bill_id' => $bill->id, 'order_id' => $order, 'discount_minor' => $amounts['discount_minor'], 'subtotal_minor' => $subtotal] + (filled($input['discount_percent'] ?? null) ? ['discount_percent' => $input['discount_percent']] : []) + (array_sum(array_column($input['lines'], 'discount')) + array_sum(array_column($input['lines'], 'discount_percent')) > 0 ? ['item_wise' => true] : []));
        }
        if ($request) {
            $counter->rows('guest_requests')->where('id', $request->id)->update([
                'customer_name' => null, 'customer_phone' => null, 'marketing_consent' => false,
                'status' => 'accepted', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'order_id' => $order, 'bill_id' => $bill->id,
            ]);
            Floor::record($counter->scope(), $tableId, $counter->staff->id, 'request.accepted', ['request_id' => $request->id, 'order_id' => $order]);
        }
        if ($home) {
            $counter->rows('delivery_requests')->where('id', $home->id)->update(['status' => 'accepted', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'order_id' => $order, 'bill_id' => $bill->id]);
            $counter->audit('delivery.accepted', ['request_id' => $home->id, 'order_id' => $order, 'bill_id' => $bill->id]);
        }
        if ($mode === 'pay_first') {
            $this->recordSettlement($counter, $bill, $payments, $total);
        }

        return $bill->id;
    }

    /**
     * Prices an order from the server's menu. Taxes come from the menu (named rates picked per item) once the restaurant has
     * defined any; before that, staff type VAT, SD and service charge by hand as before.
     *
     * @return array{0:array,1:array,2:array,3:int} line snapshots (with their share of discount and tax), amounts, included tax, subtotal
     */
    public function pricing(Counter $counter, array $lines, array $input, bool $verifyPrices): array
    {
        $restaurant = $counter->staff->restaurant_id;
        $menu = Menu::available($counter)->whereIn('p.id', array_column($lines, 'product_id'))->get()->keyBy('id');
        if (isset($input['home_delivery_id'], $input['home_charge_product'])) {
            // the fixed delivery charge of a home delivery request: a hidden system item priced by the request, never sold from a menu
            $system = DB::table('menu_products')->where('restaurant_id', $restaurant)->where('is_system', true)->where('id', $input['home_charge_product'])->first();
            if ($system) {
                $menu->put((int) $system->id, (object) ['id' => (int) $system->id, 'name' => $system->name, 'price_minor' => (int) $input['home_charge']]);
            }
        }
        $snapshots = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $product = $menu->get($line['product_id']);
            abort_unless($product && (! $verifyPrices || (int) $product->price_minor === (int) $line['unit_price_minor']), 409, 'The menu changed. Refresh it, then remove and re-add any changed items.');
            // Complimentary units stay on the line (kitchen, stock and delivery use the full quantity) but are never priced.
            $comp = (int) ($line['comp'] ?? 0);
            if ($comp < 0 || $comp > (int) $line['quantity']) {
                throw ValidationException::withMessages(['complimentary' => 'The free quantity must be a whole number from 1 up to the item quantity.']);
            }
            if ($comp > 0) {
                abort_unless($counter->can('pos.complimentary'), 403, 'You are not allowed to give complimentary items.');
                $reason = trim((string) ($line['comp_reason'] ?? ''));
                if ($verifyPrices && ($reason === '' || mb_strlen($reason) > 300)) {
                    throw ValidationException::withMessages(['complimentary' => 'Enter a private reason (up to 300 characters) for each complimentary item.']);
                }
            }
            $subtotal += (int) $product->price_minor * ((int) $line['quantity'] - $comp);
            $snapshots[] = [
                'product_id' => $product->id, 'product_name' => $product->name,
                'unit_price_minor' => $product->price_minor, 'quantity' => $line['quantity'], 'note' => $line['note'] ?? null,
                'comp_quantity' => $comp,
            ];
        }
        abort_if($subtotal > Money::MAX_MINOR, 422, 'This order exceeds the maximum bill amount.');

        $amounts = ['subtotal_minor' => $subtotal, 'discount_minor' => Money::minor($input['discount'] ?? '0')];
        // Item wise: each cart line may carry its own discount (an amount for the whole line, or a percent of it).
        $own = [];
        foreach ($lines as $i => $line) {
            $own[$i] = self::lineDiscount($line, (int) $snapshots[$i]['unit_price_minor'] * ((int) $snapshots[$i]['quantity'] - (int) $snapshots[$i]['comp_quantity']));
        }
        $itemWise = array_sum($own) > 0;
        if ($itemWise) {
            if ($amounts['discount_minor'] > 0 || (float) ($input['discount_percent'] ?? 0) > 0) {
                throw ValidationException::withMessages(['discount' => 'Use a discount on the whole order or on single items, not both.']);
            }
            $amounts['discount_minor'] = array_sum($own);
        }
        if (! $itemWise && filled($input['discount_percent'] ?? null)) {
            [$whole, $fraction] = array_pad(explode('.', $input['discount_percent'], 2), 2, '');
            $basisPoints = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
            if ($basisPoints > 10000 || ($amounts['discount_minor'] > 0 && $basisPoints > 0)) {
                throw ValidationException::withMessages(['discount' => 'Give the discount as an amount or as a percent up to 100, not both.']);
            }
            if ($basisPoints > 0) {
                $amounts['discount_minor'] = intdiv($subtotal * $basisPoints * 2 + 10000, 20000);
            }
        }
        $included = ['vat_incl_minor' => 0, 'sd_incl_minor' => 0, 'service_incl_minor' => 0];
        $manual = ['vat' => Money::minor($input['vat'] ?? '0'), 'sd' => Money::minor($input['sd'] ?? '0'), 'service' => Money::minor($input['service'] ?? '0')];
        $weights = array_map(fn ($line) => (int) $line['unit_price_minor'] * ((int) $line['quantity'] - (int) $line['comp_quantity']), $snapshots);
        if (Tax::configured($restaurant)) {
            if (array_sum($manual) > 0) {
                throw ValidationException::withMessages(['vat' => 'Taxes are worked out from the menu. Remove the typed VAT, SD and service charge.']);
            }
            $tax = Tax::calculate(array_map(fn ($line) => ['quantity' => (int) $line['quantity'] - (int) $line['comp_quantity']] + $line, $snapshots), Tax::profiles($restaurant, array_column($snapshots, 'product_id')));
            foreach (['vat', 'sd', 'service'] as $kind) {
                $amounts[$kind.'_minor'] = $tax[$kind];
                $included[$kind.'_incl_minor'] = $tax[$kind.'_incl'];
            }
            $excl = array_column($tax['lines'], 'excl');
            $incl = array_column($tax['lines'], 'incl');
        } else {
            abort_if(array_sum($manual) > 0 && ! $counter->can('pos.charges'), 403, 'You are not allowed to add charges.');
            foreach ($manual as $kind => $value) {
                $amounts[$kind.'_minor'] = $value;
            }
            $excl = Tax::split(array_sum($manual), $weights);
            $incl = array_fill(0, count($snapshots), 0);
        }
        if ($amounts['discount_minor'] > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'The discount cannot exceed the subtotal.']);
        }
        $discounts = $itemWise ? array_values($own) : Tax::split($amounts['discount_minor'], $weights);
        foreach ($snapshots as $i => &$snapshot) {
            $snapshot += ['discount_minor' => $discounts[$i], 'tax_excl_minor' => $excl[$i], 'tax_incl_minor' => $incl[$i]];
        }
        unset($snapshot);

        return [$snapshots, $amounts, $included, $subtotal];
    }

    /** The discount typed on one cart line: an amount for the line or a percent of it; never more than the line. */
    private static function lineDiscount(array $line, int $lineTotal): int
    {
        $percent = $line['discount_percent'] ?? null;
        $amount = Money::minor($line['discount'] ?? '0');
        if (filled($percent) && (float) $percent > 0) {
            if ($amount > 0) {
                throw ValidationException::withMessages(['discount' => 'Give an item discount as an amount or as a percent, not both.']);
            }
            [$whole, $fraction] = array_pad(explode('.', $percent, 2), 2, '');
            $basisPoints = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
            $amount = intdiv($lineTotal * $basisPoints * 2 + 10000, 20000);
        }
        if ($amount > $lineTotal) {
            throw ValidationException::withMessages(['discount' => 'An item discount cannot be more than the item total.']);
        }

        return $amount;
    }

    /**
     * The bill total after rounding to the nearest whole taka (half up), when the branch uses it, and the signed difference.
     *
     * @return array{0:int,1:int}
     */
    public function rounded(Counter $counter, int $exact): array
    {
        if (! $counter->branch->round_to_taka) {
            return [$exact, 0];
        }
        $total = intdiv($exact + 50, 100) * 100;

        return [$total, $total - $exact];
    }

    private function settle(Counter $counter, array $input): int
    {
        abort_unless($counter->can('pos.settle'), 403, 'You are not allowed to take payments.');
        $bill = $this->bill($counter, $input['bill_id']);
        abort_unless($bill->mode === 'pay_later' && $bill->status === 'open', 409, 'This bill is no longer open.');
        abort_unless($counter->rows('pos_orders')->where('bill_id', $bill->id)->where('status', 'accepted')->exists(), 409, 'The bill has no active orders.');
        $total = $this->totals($counter, $bill->id)['total_minor'];
        // A reservation advance held for this visit is applied first. The sale is still recognised once, at the full total;
        // only the remainder is taken as a payment.
        $advance = Bookings::heldForBill($counter, $bill);
        $applied = $advance ? min(Bookings::remaining($advance), $total) : 0;
        $payments = [];
        if ($total - $applied > 0) {
            $payments = $this->payments($counter, $input, $total - $applied);
        } elseif (! ($input['confirmed'] ?? false)) {
            throw ValidationException::withMessages(['payment' => 'Explicitly confirm that nothing is due on this bill (an advance or complimentary items cover it).']);
        }
        if ($advance && $applied > 0) {
            Bookings::applyToBill($counter, $advance, $bill->id, $applied);
        }
        $this->recordSettlement($counter, $bill, $payments, $total, $applied);

        return $bill->id;
    }

    /**
     * The payments for a bill, checked: one or several methods, each non-cash one with a reference, adding up to exactly what is due.
     * Change is only ever given from the cash part: the cashier may enter cash received, and only the amount kept is recorded.
     * The older single fields (method, paid_amount, reference) still work as one payment of the full amount.
     *
     * @return array<int, array{method:string, amount:int, reference:?string, tendered:?int}>
     */
    private function payments(Counter $counter, array $input, int $due): array
    {
        $legacy = ! isset($input['payments']);
        $rows = $input['payments'] ?? [['method' => $input['method'] ?? null, 'amount' => $input['paid_amount'] ?? null, 'reference' => $input['reference'] ?? null]];
        $fail = fn () => throw ValidationException::withMessages(['payment' => 'Explicitly confirm payment with an enabled method and enter a reference for non-cash payments.']);
        if ($due === 0) {
            // everything on the order is complimentary: nothing is paid, so no payment is recorded; only an explicit confirmation is needed
            if (! ($input['confirmed'] ?? false) || array_filter($input['payments'] ?? []) !== [] || filled($input['paid_amount'] ?? null)) {
                throw ValidationException::withMessages(['payment' => 'Nothing is due because every item is complimentary. Confirm that, without entering a payment.']);
            }

            return [];
        }
        if (! ($input['confirmed'] ?? false) || $rows === [] || count($rows) > 4) {
            $fail();
        }
        $payments = [];
        $seen = [];
        foreach ($rows as $row) {
            $method = $row['method'] ?? null;
            if (! in_array($method, $counter->methods(), true) || isset($seen[$method]) || ($method !== 'cash' && blank($row['reference'] ?? null))) {
                $fail();
            }
            $seen[$method] = true;
            $amount = isset($row['amount']) ? Money::minor($row['amount']) : null;
            if ($amount === null && $legacy) {
                abort(409, 'The payment amount must match the current bill total.');
            }
            $tendered = $method === 'cash' && filled($row['tendered'] ?? null) ? Money::minor($row['tendered']) : null;
            if ($amount === null || $amount <= 0 || ($tendered !== null && $tendered < $amount)) {
                throw ValidationException::withMessages(['payment' => 'Enter a payment amount for each method. Cash received cannot be less than the cash amount.']);
            }
            $payments[] = ['method' => $method, 'amount' => $amount, 'reference' => $row['reference'] ?? null, 'tendered' => $tendered];
        }
        abort_unless(array_sum(array_column($payments, 'amount')) === $due, 409, 'The payment amount must match the current bill total.');

        return $payments;
    }

    private function recordSettlement(Counter $counter, PosBill $bill, array $payments, int $total, int $applied = 0): void
    {
        foreach ($payments as $seq => $payment) {
            $this->payment($counter, $bill, 'payment', $payment['method'], $payment['amount'], $payment['reference'], $seq + 1, $payment['tendered']);
        }
        $bill->update(['status' => 'settled', 'settled_total_minor' => $total, 'settled_at' => now()]);
        Floor::closeForBill($counter, $bill->id);
        Consumption::forBill($counter, $bill->id, 'settled');
        $counter->audit('payment.confirmed', [
            'bill_id' => $bill->id, 'method' => count($payments) === 1 ? $payments[0]['method'] : (count($payments) > 1 ? 'split' : null),
            'payments' => array_map(fn ($payment) => ['method' => $payment['method'], 'amount_minor' => $payment['amount']], $payments),
            'amount_minor' => $total - $applied, 'advance_applied_minor' => $applied,
        ]);
    }

    private function adjust(Counter $counter, array $input): int
    {
        $action = $input['action'];
        $bill = $this->bill($counter, $input['bill_id']);
        if ($action === 'reverse') {
            // One simple "void" for the order screen: an unpaid bill is voided; a paid bill is refunded in full or in part (even 0) and closed.
            $action = $bill->status === 'open' ? 'void' : 'refund';
            $input = ['action' => $action, 'kitchen_started' => true, 'stock' => 'waste', 'confirmed' => true, 'reference' => 'Voided from order details', 'everything' => true] + $input;
            $input['reason'] = filled($input['reason'] ?? null) ? $input['reason'] : 'Voided from order details';
        }
        abort_unless($counter->can('pos.'.$action), 403, 'You are not allowed to do this.');
        abort_unless($bill->status === ($action === 'refund' ? 'settled' : 'open'), 409, 'This adjustment is no longer available.');
        $orders = $counter->rows('pos_orders')->where('bill_id', $bill->id);

        $details = ['bill_id' => $bill->id, 'reason' => $input['reason']];

        if ($action === 'refund') {
            abort_if($counter->rows('reservation_advances')->where('applied_bill_id', $bill->id)->exists(), 409, 'This bill used a reservation advance. Refunds of such bills are not decided yet; ask the owner.');
            $details += $this->refund($counter, $bill, $orders, $input);
        } else {
            if ($action === 'cancel') {
                $order = (clone $orders)->where('id', $input['order_id'])->firstOrFail();
                abort_unless($order->status === 'accepted', 409, 'This order has already been cancelled.');
                $orders->where('id', $order->id);
                [$started, $stock] = $this->startedFood($counter, [$order->id], $input);
                Consumption::reverse($counter, $stock === 'waste' ? [] : [$order->id], 'Order cancelled');
                $details['order_id'] = $order->id;
                $details += $started ? ['kitchen_started' => true, 'stock' => $stock] : [];
            } else {
                [$started, $stock] = $this->startedFood($counter, (clone $orders)->where('status', 'accepted')->pluck('id')->all(), $input);
                Consumption::reverse($counter, $stock === 'waste' ? array_values(array_diff((clone $orders)->where('status', 'accepted')->pluck('id')->all(), $started)) : (clone $orders)->where('status', 'accepted')->pluck('id')->all(), 'Bill voided');
                $details += $started ? ['kitchen_started' => true, 'stock' => $stock] : [];
                $bill->update(['status' => 'voided']);
                Floor::closeForBill($counter, $bill->id);
            }
            $orders->where('status', 'accepted')->update([
                'status' => 'cancelled', 'preparation_status' => 'cancelled', 'updated_at' => now(),
            ]);
        }

        $counter->audit('bill.'.$action, $details);

        return $bill->id;
    }

    private function payment(Counter $counter, PosBill $bill, string $kind, string $method, int $total, ?string $reference, int $seq = 1, ?int $tendered = null): void
    {
        DB::table('pos_payments')->insert($counter->scope() + [
            'bill_id' => $bill->id, 'kind' => $kind, 'method' => $method, 'amount_minor' => $total, 'seq' => $seq, 'tendered_minor' => $tendered,
            'reference' => $reference, 'staff_id' => $counter->staff->id, 'created_at' => now(),
        ]);
    }

    /**
     * Refund whole dishes (a line and a quantity), or everything still unrefunded when no lines are sent. A dish's refund is its price,
     * less its share of the discount, plus its share of the tax added on top; the last unit takes the exact remainder so parts add up.
     * Money goes back through the methods the bill was paid with, never more than each one received. Stock is not touched by a
     * refund after cooking (the owner's return-or-waste choice, D42, is a later step).
     */
    private function refund(Counter $counter, PosBill $bill, $orders, array $input): array
    {
        $open = $counter->rows('pos_order_lines')->whereIn('order_id', (clone $orders)->where('status', 'accepted')->pluck('id'))->whereRaw('refunded_qty < quantity - comp_quantity')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_if($open->isEmpty(), 409, 'Everything on this bill was already refunded.');
        $wanted = [];
        foreach ($input['lines'] ?? [] as $row) {
            $wanted[(int) $row['line_id']] = ($wanted[(int) $row['line_id']] ?? 0) + (int) $row['quantity'];
        }
        $partial = isset($input['lines']);
        if (! $partial) {
            foreach ($open as $line) {
                $wanted[$line->id] = (int) $line->quantity - (int) $line->comp_quantity - (int) $line->refunded_qty;
            }
        }
        $total = 0;
        $parts = [];
        foreach ($wanted as $id => $quantity) {
            $line = $open->get($id);
            $left = $line ? (int) $line->quantity - (int) $line->comp_quantity - (int) $line->refunded_qty : 0;
            if (! $line || $quantity < 1 || $quantity > $left) {
                throw ValidationException::withMessages(['refund' => 'Pick dishes and quantities that are still on this bill and not yet refunded.']);
            }
            $value = ((int) $line->quantity - (int) $line->comp_quantity) * (int) $line->unit_price_minor - (int) $line->discount_minor + (int) $line->tax_excl_minor - (int) $line->refunded_minor;
            $amount = $quantity === $left ? $value : intdiv($value * $quantity * 2 + $left, 2 * $left);
            $parts[$id] = [$quantity, $amount];
            $total += $amount;
        }
        // The last refund of a bill also gives back the rounding that was added to (or taken off) the total, so the customer
        // always gets back exactly what was paid.
        if ($open->every(fn ($line) => ($wanted[$line->id] ?? 0) === (int) $line->quantity - (int) $line->comp_quantity - (int) $line->refunded_qty)) {
            $rounding = (int) (clone $orders)->where('status', 'accepted')->sum('rounding_minor');
            $last = array_key_last($parts);
            $adjusted = max(0, $parts[$last][1] + $rounding);
            $total += $adjusted - $parts[$last][1];
            $parts[$last][1] = $adjusted;
        }
        abort_if($total <= 0 && ! ($input['everything'] ?? false), 409, 'There is nothing to refund for the dishes picked.');
        // The manager may give back less than the suggested amount (never more); the reason is already required and audited.
        $suggested = $total;
        if (filled($input['amount'] ?? null)) {
            $typed = Money::minor($input['amount']);
            if ($typed < (($input['everything'] ?? false) ? 0 : 1) || $typed > $suggested) {
                throw ValidationException::withMessages(['amount' => 'The most you can return is '.Money::display($suggested).'.']);
            }
            if ($typed < $suggested) {
                $share = Tax::split($typed, array_map(fn ($part) => $part[1], $parts));
                foreach (array_keys($parts) as $n => $id) {
                    $parts[$id][1] = $share[$n];
                }
                $total = $typed;
            }
        }
        $touched = $open->only(array_keys($parts))->pluck('order_id')->unique()->all();
        [$started, $stock] = $this->startedFood($counter, $touched, $input);

        $capacity = [];
        foreach ($counter->rows('pos_payments')->where('bill_id', $bill->id)->orderBy('id')->get() as $payment) {
            $capacity[$payment->method] = ($capacity[$payment->method] ?? 0) + ($payment->kind === 'payment' ? 1 : -1) * (int) $payment->amount_minor;
        }
        $payouts = [];
        $method = $input['method'] ?? null;
        if ($method !== null && $partial) {
            abort_unless(($capacity[$method] ?? 0) >= $total, 409, 'That method received less than this refund. Pick another method, or refund fewer dishes.');
            $payouts[$method] = $total;
        } else {
            $rest = $total;
            foreach ($capacity as $name => $room) {
                $take = min($room, $rest);
                if ($take > 0) {
                    $payouts[$name] = $take;
                    $rest -= $take;
                }
            }
            abort_if($rest > 0, 409, 'The bill has less left to refund than this amount.');
        }
        if (! ($input['confirmed'] ?? false) || (collect($payouts)->keys()->contains(fn ($name) => $name !== 'cash') && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['refund' => 'Confirm the refund and enter a reference for non-cash refunds.']);
        }

        $seq = (int) $counter->rows('pos_payments')->where('bill_id', $bill->id)->where('kind', 'refund')->max('seq');
        foreach ($payouts as $name => $amount) {
            $this->payment($counter, $bill, 'refund', $name, $amount, $input['reference'] ?? null, ++$seq);
        }
        foreach ($parts as $id => [$quantity, $amount]) {
            $counter->rows('pos_order_lines')->where('id', $id)->update(['refunded_qty' => DB::raw('refunded_qty + '.$quantity), 'refunded_minor' => DB::raw('refunded_minor + '.$amount)]);
            DB::table('pos_refund_lines')->insert($counter->scope() + ['bill_id' => $bill->id, 'order_line_id' => $id, 'quantity' => $quantity, 'amount_minor' => $amount, 'staff_id' => $counter->staff->id, 'reason' => $input['reason'], 'created_at' => now()]);
        }
        $remaining = $counter->rows('pos_order_lines')->whereIn('order_id', (clone $orders)->where('status', 'accepted')->pluck('id'))->whereRaw('refunded_qty < quantity - comp_quantity')->exists();
        // Food the kitchen already started: the manager chose to return the stock or write it off. Stock moves per order, so it can
        // only be returned once every dish of that order is refunded; the kitchen ticket is cancelled at the same point.
        $finished = array_values(array_filter($started, fn ($order) => ! $counter->rows('pos_order_lines')->where('order_id', $order)->whereRaw('refunded_qty < quantity - comp_quantity')->exists()));
        if ($finished) {
            $counter->rows('pos_orders')->whereIn('id', $finished)->whereNull('delivered_at')->update(['preparation_status' => 'cancelled', 'updated_at' => now()]);
            Consumption::reverse($counter, $stock === 'return' ? $finished : [], 'Refunded after preparation started');
        }
        if (! $remaining) {
            $bill->update(['status' => 'refunded']);
            // nothing was prepared for tickets still queued, so their stock goes back; food already started is not reversed (D42)
            Consumption::reverse($counter, (clone $orders)->where('status', 'accepted')->where('preparation_status', 'queued')->pluck('id')->all(), 'Bill refunded before preparation');
            (clone $orders)->where('preparation_status', 'queued')->update(['preparation_status' => 'cancelled', 'updated_at' => now()]);
            (clone $orders)->where('status', 'accepted')->update(['status' => 'refunded', 'updated_at' => now()]);
        }

        return ['amount_minor' => $total, 'suggested_minor' => $suggested, 'partial' => $remaining || $partial, 'lines' => array_map(fn ($part) => $part[0], $parts), 'methods' => $payouts]
            + ($started ? ['kitchen_started' => $started, 'stock' => $stock, 'stock_returned_for' => $stock === 'return' ? $finished : []] : []);
    }

    /**
     * Orders the kitchen already started (preparing or ready). Cancelling or refunding them needs an explicit confirmation and the
     * manager's choice of what happens to the stock (D42): return it, or write it off as wasted.
     *
     * @return array{0:array<int,int>,1:?string}
     */
    private function startedFood(Counter $counter, array $orderIds, array $input): array
    {
        $started = $counter->rows('pos_orders')->whereIn('id', $orderIds)->whereIn('preparation_status', ['preparing', 'ready'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! $started) {
            return [[], null];
        }
        if (! ($input['kitchen_started'] ?? false) || ! in_array($input['stock'] ?? null, ['return', 'waste'], true)) {
            throw ValidationException::withMessages(['refund' => 'The kitchen already started this food. Confirm that, and choose whether the stock goes back or is wasted.']);
        }

        return [$started, $input['stock']];
    }
}
