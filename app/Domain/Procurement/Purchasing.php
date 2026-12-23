<?php

namespace App\Domain\Procurement;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reports\Expenses;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Requisition -> approval -> purchase orders (drafts, then placed by a person) -> receipts -> payables -> payments.
 * Every step needs a person with the right permission. A receipt posts stock once and creates one expense; supplier
 * payments only change that expense's "paid" amount, so nothing is counted twice.
 */
final class Purchasing
{
    public static function requisition(Counter $counter, int|string $id, bool $lock = false): object
    {
        $query = $counter->rows('requisitions')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public static function lines(Counter $counter, int $requisition)
    {
        return DB::table('requisition_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->leftJoin('suppliers as s', fn ($j) => $j->on('s.restaurant_id', '=', 'l.restaurant_id')->on('s.id', '=', 'l.supplier_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.branch_id', $counter->branch->id)->where('l.requisition_id', $requisition)->orderBy('l.id')
            ->get(['l.*', 'i.name as ingredient', 'i.base_unit', 's.name as supplier']);
    }

    /** Starts a draft. With $fromWarnings it takes every "order now" and "stockout risk" ingredient with its recommended quantity. */
    public static function create(Counter $counter, bool $fromWarnings, ?string $note): int
    {
        abort_unless($counter->can('procurement.request'), 403);
        $id = DB::table('requisitions')->insertGetId($counter->scope() + ['status' => 'draft', 'note' => $note, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        if ($fromWarnings) {
            foreach (Forecast::run($counter) as $row) {
                if (in_array($row['status'], ['order_now', 'stockout'], true) && $row['quantity'] > 0) {
                    DB::table('requisition_lines')->insert($counter->scope() + ['requisition_id' => $id, 'ingredient_id' => $row['ingredient']->id, 'quantity_milli' => $row['quantity'], 'supplier_id' => $row['item']?->supplier_id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
        $counter->audit('requisition.created', ['requisition_id' => $id, 'from_warnings' => $fromWarnings]);

        return $id;
    }

    public static function addLine(Counter $counter, int $id, array $input): void
    {
        abort_unless($counter->can('procurement.request'), 403);
        $req = self::requisition($counter, $id, true);
        abort_unless($req->status === 'draft', 409, 'Only a draft can be changed.');
        $ingredient = DB::table('ingredients')->where('restaurant_id', $counter->staff->restaurant_id)->where('is_active', true)->where('id', $input['ingredient_id'])->first();
        if (! $ingredient) {
            throw ValidationException::withMessages(['ingredient_id' => 'Choose an active ingredient.']);
        }
        $milli = Units::milli($input['quantity'], $input['unit'], $ingredient->base_unit);
        $supplier = $input['supplier_id'] ?? null;
        if ($supplier && ! DB::table('suppliers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $supplier)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose an active supplier.']);
        }
        $line = $counter->rows('requisition_lines')->where('requisition_id', $id)->where('ingredient_id', $ingredient->id);
        if ($line->exists()) {
            throw ValidationException::withMessages(['quantity' => 'This ingredient is already on the requisition. Remove it first.']);
        }
        DB::table('requisition_lines')->insert($counter->scope() + ['requisition_id' => $id, 'ingredient_id' => $ingredient->id, 'quantity_milli' => $milli, 'supplier_id' => $supplier ?: null, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function removeLine(Counter $counter, int $id, int $line): void
    {
        abort_unless($counter->can('procurement.request'), 403);
        abort_unless(self::requisition($counter, $id, true)->status === 'draft', 409, 'Only a draft can be changed.');
        $counter->rows('requisition_lines')->where('requisition_id', $id)->where('id', $line)->delete();
    }

    public static function submit(Counter $counter, int $id): void
    {
        abort_unless($counter->can('procurement.request'), 403);
        $req = self::requisition($counter, $id, true);
        abort_unless($req->status === 'draft', 409, 'This requisition was already submitted.');
        abort_unless($counter->rows('requisition_lines')->where('requisition_id', $id)->exists(), 422, 'Add at least one ingredient.');
        $counter->rows('requisitions')->where('id', $id)->update(['status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now()]);
        $counter->audit('requisition.submitted', ['requisition_id' => $id]);
    }

    /** Approving turns the lines into purchase order drafts, one per supplier. Nothing is ordered yet. */
    public static function decide(Counter $counter, int $id, bool $approve, ?string $note): array
    {
        abort_unless($counter->can('procurement.approve'), 403);
        $req = self::requisition($counter, $id, true);
        abort_unless($req->status === 'submitted', 409, 'This requisition is not waiting for a decision.');
        if (! $approve && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Write why it is rejected.']);
        }
        $orders = [];
        if ($approve) {
            $preferred = SupplierPlan::onDate($counter, $counter->businessDate());
            $groups = [];
            $missing = [];
            foreach (self::lines($counter, $id) as $line) {
                $supplier = $line->supplier_id ?? $preferred->get($line->ingredient_id)?->supplier_id;
                if (! $supplier) {
                    $missing[] = $line->ingredient;

                    continue;
                }
                $groups[$supplier][] = $line;
            }
            if ($missing) {
                throw ValidationException::withMessages(['note' => 'No supplier chosen for: '.implode(', ', $missing).'. Set a preferred supplier or pick one on the line.']);
            }
            $restaurant = $counter->staff->restaurant_id;
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();   // one numbering sequence per restaurant
            foreach ($groups as $supplier => $lines) {
                $number = 'PO-'.str_pad((string) (DB::table('purchase_orders')->where('restaurant_id', $restaurant)->count() + 1), 5, '0', STR_PAD_LEFT);
                $po = DB::table('purchase_orders')->insertGetId($counter->scope() + ['supplier_id' => $supplier, 'requisition_id' => $id, 'number' => $number, 'status' => 'draft', 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($lines as $line) {
                    $price = (int) DB::table('supplier_items')->where('restaurant_id', $restaurant)->where('supplier_id', $supplier)->where('ingredient_id', $line->ingredient_id)->value('price_minor');
                    DB::table('purchase_order_lines')->insert($counter->scope() + ['purchase_order_id' => $po, 'ingredient_id' => $line->ingredient_id, 'ordered_milli' => $line->quantity_milli, 'price_minor' => $price, 'created_at' => now(), 'updated_at' => now()]);
                }
                $orders[] = $po;
            }
        }
        $counter->rows('requisitions')->where('id', $id)->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'decision_note' => filled($note) ? trim($note) : null, 'updated_at' => now()]);
        $counter->audit($approve ? 'requisition.approved' : 'requisition.rejected', ['requisition_id' => $id, 'purchase_orders' => $orders]);

        return $orders;
    }

    public static function order(Counter $counter, int|string $id, bool $lock = false): object
    {
        $query = $counter->rows('purchase_orders')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public static function orderLines(Counter $counter, int $po)
    {
        return DB::table('purchase_order_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.branch_id', $counter->branch->id)->where('l.purchase_order_id', $po)->orderBy('l.id')->get(['l.*', 'i.name as ingredient', 'i.base_unit']);
    }

    /** Placing the order is the second human approval; it sets the expected date from the longest lead time on the order. */
    public static function place(Counter $counter, int $id): void
    {
        abort_unless($counter->can('procurement.place') || $counter->can('procurement.approve'), 403);
        $po = self::order($counter, $id, true);
        abort_unless($po->status === 'draft', 409, 'This order was already placed or cancelled.');
        $lead = (int) DB::table('supplier_items')->where('restaurant_id', $po->restaurant_id)->where('supplier_id', $po->supplier_id)
            ->whereIn('ingredient_id', $counter->rows('purchase_order_lines')->where('purchase_order_id', $id)->select('ingredient_id'))->max('lead_days');
        $expected = now('Asia/Dhaka')->addDays($lead ?: Forecast::DEFAULT_LEAD)->toDateString();
        $counter->rows('purchase_orders')->where('id', $id)->update(['status' => 'ordered', 'ordered_by' => $counter->staff->id, 'ordered_at' => now(), 'expected_on' => $expected, 'updated_at' => now()]);
        $counter->audit('purchase_order.placed', ['purchase_order_id' => $id, 'expected_on' => $expected]);
    }

    public static function cancel(Counter $counter, int $id, ?string $reason): void
    {
        abort_unless($counter->can('procurement.place') || $counter->can('procurement.approve'), 403);
        $po = self::order($counter, $id, true);
        abort_unless(in_array($po->status, ['draft', 'ordered'], true), 409, 'Orders that already received goods cannot be cancelled.');
        abort_if($counter->rows('purchase_receipts')->where('purchase_order_id', $id)->exists(), 409, 'Orders that already received goods cannot be cancelled.');
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Write the reason.']);
        }
        $counter->rows('purchase_orders')->where('id', $id)->update(['status' => 'cancelled', 'note' => trim($reason), 'updated_at' => now()]);
        ChefDemand::release($counter, $id);
        $counter->audit('purchase_order.cancelled', ['purchase_order_id' => $id, 'reason' => $reason]);
    }

    /** @param array<int,array{quantity:string,unit:string}> $quantities po line id => quantity */
    public static function receive(Counter $counter, int $id, array $quantities, ?string $invoice, string $key): void
    {
        abort_unless($counter->can('procurement.receive'), 403);
        abort_unless(app(ModuleAccess::class)->branchHasModule($counter->staff->restaurant_id, $counter->branch->id, 'inventory'), 409, 'The Recipes and inventory module is needed to receive stock.');
        $key = strtolower($key);
        if ($counter->rows('purchase_receipts')->where('request_key', $key)->exists()) {
            return;
        }
        $po = self::order($counter, $id, true);
        abort_unless(in_array($po->status, ['ordered', 'partial'], true), 409, 'This order is not open for receiving.');
        $supplier = DB::table('suppliers')->where('restaurant_id', $po->restaurant_id)->where('id', $po->supplier_id)->first();
        $lines = self::orderLines($counter, $id)->keyBy('id');
        $received = [];
        foreach ($quantities as $lineId => $entry) {
            if (blank($entry['quantity'] ?? null) || (float) $entry['quantity'] === 0.0) {
                continue;
            }
            $line = $lines->get((int) $lineId) ?? abort(404);
            $milli = Units::milli($entry['quantity'], $entry['unit'] ?? $line->base_unit, $line->base_unit, 'quantity');
            if ($milli > $line->ordered_milli - $line->received_milli) {
                throw ValidationException::withMessages(['quantity' => "More than is still due for {$line->ingredient}."]);
            }
            $received[] = [$line, $milli];
        }
        if (! $received) {
            throw ValidationException::withMessages(['quantity' => 'Enter the quantity that arrived.']);
        }
        $receipt = DB::table('purchase_receipts')->insertGetId($counter->scope() + [
            'purchase_order_id' => $id, 'supplier_id' => $po->supplier_id, 'invoice_ref' => filled($invoice) ? trim($invoice) : null, 'total_minor' => 0,
            'request_key' => $key, 'received_by' => $counter->staff->id, 'created_at' => now(),
        ]);
        $total = 0;
        foreach ($received as [$line, $milli]) {
            $amount = Units::cost([$milli, 1], (int) $line->price_minor, $line->base_unit);
            $movement = DB::table('stock_movements')->insertGetId($counter->scope() + [
                'ingredient_id' => $line->ingredient_id, 'kind' => 'receipt', 'quantity_milli' => $milli, 'unit_cost_minor' => (int) $line->price_minor,
                'reference' => $po->number.($invoice ? ' / '.$invoice : ''), 'staff_id' => $counter->staff->id, 'created_at' => now(),
            ]);
            DB::table('purchase_receipt_lines')->insert($counter->scope() + ['receipt_id' => $receipt, 'po_line_id' => $line->id, 'ingredient_id' => $line->ingredient_id, 'quantity_milli' => $milli, 'price_minor' => (int) $line->price_minor, 'line_total_minor' => $amount, 'movement_id' => $movement]);
            $counter->rows('purchase_order_lines')->where('id', $line->id)->update(['received_milli' => $line->received_milli + $milli, 'updated_at' => now()]);
            $total += $amount;
        }
        $counter->rows('purchase_receipts')->where('id', $receipt)->update(['total_minor' => $total]);   // owed to the supplier; the expense is recorded when it is paid (D46)
        $open = $counter->rows('purchase_order_lines')->where('purchase_order_id', $id)->whereColumn('received_milli', '<', 'ordered_milli')->exists();
        $counter->rows('purchase_orders')->where('id', $id)->update(['status' => $open ? 'partial' : 'received', 'updated_at' => now()]);
        $counter->audit('purchase_order.received', ['purchase_order_id' => $id, 'receipt_id' => $receipt, 'total_minor' => $total]);
    }

    public static function receipts(Counter $counter, int $po)
    {
        return DB::table('purchase_receipts as r')
            ->where('r.restaurant_id', $counter->staff->restaurant_id)->where('r.branch_id', $counter->branch->id)->where('r.purchase_order_id', $po)->orderBy('r.id')
            ->select('r.*')->selectRaw('COALESCE((SELECT SUM(sp.amount_minor) FROM supplier_payments sp WHERE sp.restaurant_id = r.restaurant_id AND sp.receipt_id = r.id), 0) as paid_minor')->get();
    }

    public static function pay(Counter $counter, int $receipt, array $input): void
    {
        abort_unless($counter->can('procurement.pay'), 403);
        $key = strtolower($input['key']);
        if ($counter->rows('supplier_payments')->where('request_key', $key)->exists()) {
            return;
        }
        $row = $counter->rows('purchase_receipts')->where('id', $receipt)->lockForUpdate()->firstOrFail();
        $owed = (int) $row->total_minor - (int) $counter->rows('supplier_payments')->where('receipt_id', $receipt)->sum('amount_minor');
        $amount = Money::minor($input['amount']);
        $method = $input['method'];
        if ($amount < 1 || $amount > $owed || ! in_array($method, $counter->methods(), true) || ($method !== 'cash' && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount no bigger than what is still owed, choose an enabled method and add a reference for non-cash payments.']);
        }
        $supplier = DB::table('suppliers')->where('restaurant_id', $row->restaurant_id)->where('id', $row->supplier_id)->value('name');
        // Older receipts already counted their expense when the goods arrived; newer ones count it now, for what is paid.
        $expense = $row->expense_id === null ? Expenses::payout($counter, "Supplier payment · receipt #{$receipt} from {$supplier}", $amount, $key, $input['reference'] ?? null, $method) : null;
        DB::table('supplier_payments')->insert($counter->scope() + ['receipt_id' => $receipt, 'amount_minor' => $amount, 'method' => $method, 'reference' => $input['reference'] ?? null, 'request_key' => $key, 'paid_by' => $counter->staff->id, 'expense_id' => $expense, 'created_at' => now()]);
        if ($row->expense_id !== null) {
            Expenses::addPayment($counter, (int) $row->expense_id, $amount, 'Supplier payment', $method);
        }
        $counter->audit('supplier.paid', ['receipt_id' => $receipt, 'amount_minor' => $amount, 'method' => $method]);
    }
}
