<?php

namespace App\Domain\Pos;

use App\Domain\Crm\Customers;
use App\Domain\Inventory\Consumption;
use App\Domain\Reservations\Bookings;
use App\Domain\Tables\Floor;
use App\Models\PosBill;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Billing
{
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
                'cancel', 'void', 'refund' => $this->adjust($counter, $input),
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
        $columns = ['subtotal', 'discount', 'vat', 'sd', 'service', 'total'];
        $select = implode(', ', array_map(fn ($column) => "COALESCE(SUM({$column}_minor), 0) as {$column}_minor", $columns));

        return array_map('intval', (array) $counter->rows('pos_orders')
            ->where('bill_id', $bill)->whereIn('status', ['accepted', 'refunded'])->selectRaw($select)->first());
    }

    private function order(Counter $counter, array $input): int
    {
        $mode = $counter->branch->pos_billing_mode;
        abort_unless($input['mode'] === $mode, 409, 'The branch billing mode changed. Reload the counter.');
        $bill = isset($input['bill_id']) ? $this->bill($counter, $input['bill_id']) : null;
        abort_if($bill && ($bill->status !== 'open' || $bill->mode !== 'pay_later' || $mode !== 'pay_later'), 409, 'This visit is no longer open.');

        // Table service: a visit and/or a guest request. Waiters may only order for tables they serve, and never without a table.
        $visit = null;
        $request = null;
        $tableId = null;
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
        if ($visit || $request) {
            abort_unless($counter->can('tables.order'), 403, 'You are not allowed to take table orders.');
        }
        if ($counter->staff->role === 'waiter') {
            abort_unless($visit && (int) $visit->waiter_id === $counter->staff->id, 403, 'You can only take orders for tables assigned to you.');
        }
        if ($mode === 'pay_first') {
            abort_unless($counter->can('pos.settle'), 403, 'You are not allowed to take payments.');
        }

        $lines = $input['lines'];
        $menu = Menu::available($counter)->whereIn('p.id', array_column($lines, 'product_id'))->get()->keyBy('id');
        $snapshots = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $product = $menu->get($line['product_id']);
            abort_unless($product && (int) $product->price_minor === (int) $line['unit_price_minor'], 409, 'The menu changed. Refresh it, then remove and re-add any changed items.');
            $subtotal += (int) $product->price_minor * (int) $line['quantity'];
            $snapshots[] = [
                'product_id' => $product->id, 'product_name' => $product->name,
                'unit_price_minor' => $product->price_minor, 'quantity' => $line['quantity'], 'note' => $line['note'] ?? null,
            ];
        }

        $amounts = ['subtotal_minor' => $subtotal];
        foreach (['discount', 'vat', 'sd', 'service'] as $key) {
            $amounts[$key.'_minor'] = Money::minor($input[$key] ?? '0');
        }
        abort_if($amounts['discount_minor'] > 0 && ! $counter->can('pos.discount'), 403, 'You are not allowed to give discounts.');
        abort_if(($amounts['vat_minor'] + $amounts['sd_minor'] + $amounts['service_minor']) > 0 && ! $counter->can('pos.charges'), 403, 'You are not allowed to add charges.');
        if ($amounts['discount_minor'] > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'The discount cannot exceed the subtotal.']);
        }

        $total = array_sum($amounts) - 2 * $amounts['discount_minor'];
        abort_unless($total === Money::minor($input['expected_total']), 409, 'The order total changed. Review the amount before confirming.');
        $previousTotal = $bill ? $this->totals($counter, $bill->id)['total_minor'] : 0;
        abort_if($previousTotal + $total > Money::MAX_MINOR, 422, 'This addition would exceed the maximum bill amount.');
        if ($mode === 'pay_first') {
            $this->paymentDetails($counter, $input, $total);
        }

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
            'simulated' => $counter->staff->restaurant->tenant_type !== 'production',
            'visit_label' => $mode === 'pay_later' ? ($input['visit_label'] ?? null) : null,
            'table_visit_id' => $visit?->id, 'customer_id' => $customer,
        ]);
        if ($customer && $bill->customer_id === null) {
            Customers::linkBill($counter, $bill->id, $customer);
        }

        [$businessDate, $dayNumber] = $counter->nextOrderNumber();
        $order = DB::table('pos_orders')->insertGetId($counter->scope() + $amounts + [
            'bill_id' => $bill->id, 'number' => (string) Str::ulid(),
            'business_date' => $businessDate, 'day_number' => $dayNumber,
            'collection_token' => $mode === 'pay_first' ? ($input['collection_token'] ?? null) : null,
            'status' => 'accepted', 'preparation_status' => 'queued',
            'table_id' => $tableId, 'guest_request_id' => $request?->id,
            'staff_id' => $counter->staff->id, 'total_minor' => $total,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('pos_order_lines')->insert(array_map(
            fn ($line) => $counter->scope() + ['order_id' => $order] + $line,
            $snapshots,
        ));

        if ($amounts['discount_minor'] > 0) {
            $counter->audit('discount.applied', ['bill_id' => $bill->id, 'order_id' => $order, 'discount_minor' => $amounts['discount_minor'], 'subtotal_minor' => $subtotal]);
        }
        if ($request) {
            $counter->rows('guest_requests')->where('id', $request->id)->update([
                'customer_name' => null, 'customer_phone' => null, 'marketing_consent' => false,
                'status' => 'accepted', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'order_id' => $order, 'bill_id' => $bill->id,
            ]);
            Floor::record($counter->scope(), $tableId, $counter->staff->id, 'request.accepted', ['request_id' => $request->id, 'order_id' => $order]);
        }
        if ($mode === 'pay_first') {
            $this->recordSettlement($counter, $bill, $input, $total);
        }

        return $bill->id;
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
        if ($total - $applied > 0) {
            $this->paymentDetails($counter, $input, $total - $applied);
        } elseif (! ($input['confirmed'] ?? false)) {
            throw ValidationException::withMessages(['payment' => 'Explicitly confirm that the advance covers this bill.']);
        }
        if ($advance && $applied > 0) {
            Bookings::applyToBill($counter, $advance, $bill->id, $applied);
        }
        $this->recordSettlement($counter, $bill, $input, $total, $applied);

        return $bill->id;
    }

    private function paymentDetails(Counter $counter, array $input, int $total): void
    {
        $method = $input['method'] ?? null;
        if (! ($input['confirmed'] ?? false) || ! in_array($method, $counter->methods(), true) ||
            ($method !== 'cash' && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['payment' => 'Explicitly confirm payment with an enabled method and enter a reference for non-cash payments.']);
        }
        abort_unless(isset($input['paid_amount']) && Money::minor($input['paid_amount']) === $total, 409, 'The payment amount must match the current bill total.');
    }

    private function recordSettlement(Counter $counter, PosBill $bill, array $input, int $total, int $applied = 0): void
    {
        if ($total - $applied > 0) {
            $this->payment($counter, $bill, 'payment', $input['method'], $total - $applied, $input['reference'] ?? null);
        }
        $bill->update(['status' => 'settled', 'settled_total_minor' => $total, 'settled_at' => now()]);
        Floor::closeForBill($counter, $bill->id);
        Consumption::forBill($counter, $bill->id, 'settled');
        $counter->audit('payment.confirmed', ['bill_id' => $bill->id, 'method' => $total - $applied > 0 ? $input['method'] : null, 'amount_minor' => $total - $applied, 'advance_applied_minor' => $applied]);
    }

    private function adjust(Counter $counter, array $input): int
    {
        $action = $input['action'];
        abort_unless($counter->can('pos.'.$action), 403, 'You are not allowed to do this.');
        $bill = $this->bill($counter, $input['bill_id']);
        abort_unless($bill->status === ($action === 'refund' ? 'settled' : 'open'), 409, 'This adjustment is no longer available.');
        $orders = $counter->rows('pos_orders')->where('bill_id', $bill->id);

        $details = ['bill_id' => $bill->id, 'reason' => $input['reason']];

        if ($action === 'refund') {
            abort_if($counter->rows('reservation_advances')->where('applied_bill_id', $bill->id)->exists(), 409, 'This bill used a reservation advance. Refunds of such bills are not decided yet; ask the owner.');
            $paid = $counter->rows('pos_payments')->where('bill_id', $bill->id)->where('kind', 'payment')->firstOrFail();
            if (! ($input['confirmed'] ?? false) || ($paid->method !== 'cash' && blank($input['reference'] ?? null))) {
                throw ValidationException::withMessages(['refund' => 'Confirm the full refund and enter a reference for non-cash refunds.']);
            }
            $this->payment($counter, $bill, 'refund', $paid->method, $paid->amount_minor, $input['reference'] ?? null);
            $bill->update(['status' => 'refunded']);
            // nothing was prepared for tickets still queued, so their stock goes back; food already started is not reversed (D42)
            Consumption::reverse($counter, (clone $orders)->where('status', 'accepted')->where('preparation_status', 'queued')->pluck('id')->all(), 'Bill refunded before preparation');
            (clone $orders)->where('preparation_status', 'queued')->update(['preparation_status' => 'cancelled', 'updated_at' => now()]);
            (clone $orders)->where('status', 'accepted')->update(['status' => 'refunded', 'updated_at' => now()]);
            $details['amount_minor'] = $paid->amount_minor;
        } else {
            if ($action === 'cancel') {
                $order = (clone $orders)->where('id', $input['order_id'])->firstOrFail();
                abort_unless($order->status === 'accepted', 409, 'This order has already been cancelled.');
                $orders->where('id', $order->id);
                Consumption::reverse($counter, [$order->id], 'Order cancelled');
                $details['order_id'] = $order->id;
            } else {
                Consumption::reverse($counter, (clone $orders)->where('status', 'accepted')->pluck('id')->all(), 'Bill voided');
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

    private function payment(Counter $counter, PosBill $bill, string $kind, string $method, int $total, ?string $reference): void
    {
        DB::table('pos_payments')->insert($counter->scope() + [
            'bill_id' => $bill->id, 'kind' => $kind, 'method' => $method, 'amount_minor' => $total,
            'reference' => $reference, 'staff_id' => $counter->staff->id, 'created_at' => now(),
        ]);
    }
}
