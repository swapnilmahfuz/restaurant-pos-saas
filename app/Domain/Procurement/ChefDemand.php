<?php

namespace App\Domain\Procurement;

use App\Domain\Inventory\Stock;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chef ordering and the Supply Chain Manager's view of it. A chef asks for an ingredient for a date; the Supply Chain
 * Manager is told of every new, changed or removed line; a line is locked once it is part of a purchase order. The
 * chef never sees prices. Quantities are thousandths of the base unit; each ingredient is ordered in one fixed unit.
 */
final class ChefDemand
{
    public const HORIZON_DAYS = 60;

    /** The one unit an ingredient is ordered in: kg for grams, l for millilitres, pieces for pieces. */
    public static function unit(string $base): string
    {
        return Units::per($base);
    }

    /** "2.5": the number alone, for an input box. */
    public static function plain(int $milli, string $base): string
    {
        return rtrim(rtrim(number_format($milli / (Units::UNITS[self::unit($base)][1] * 1000), 3, '.', ''), '0'), '.');
    }

    /** "2.5 kg": thousandths of the base unit in the ordering unit. */
    public static function amount(int $milli, string $base): string
    {
        $unit = self::unit($base);
        $perUnit = Units::UNITS[$unit][1];
        $value = $milli / ($perUnit * 1000);

        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.').' '.$unit;
    }

    public static function today(Counter $counter): Carbon
    {
        return Carbon::parse($counter->businessDate(), 'Asia/Dhaka')->startOfDay();
    }

    public static function neededOn(Counter $counter, ?string $date): Carbon
    {
        $today = self::today($counter);
        if (blank($date)) {
            return $today->copy()->addDay();
        }
        try {
            $day = Carbon::createFromFormat('Y-m-d', $date, 'Asia/Dhaka')->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => 'Choose a date.']);
        }
        if ($day->lt($today) || $day->gt($today->copy()->addDays(self::HORIZON_DAYS))) {
            throw ValidationException::withMessages(['date' => 'Choose today or a day within the next '.self::HORIZON_DAYS.' days.']);
        }

        return $day;
    }

    /** The shop window: active ingredients with live stock and what this branch already asked for on the date. No prices. */
    public static function shelf(Counter $counter, string $date, ?string $search, ?string $category)
    {
        $onHand = Stock::onHand($counter);
        $asked = $counter->rows('chef_demand_lines')->where('needed_on', $date)->get()->keyBy('ingredient_id');

        return DB::table('ingredients')->where('restaurant_id', $counter->staff->restaurant_id)->where('is_active', true)
            ->when(filled($search), fn ($q) => $q->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when(filled($category), fn ($q) => $category === '__none' ? $q->whereNull('category') : $q->where('category', $category))
            ->orderBy('name')->get(['id', 'name', 'base_unit', 'category'])
            ->map(function ($row) use ($onHand, $asked) {
                $row->on_hand = (int) ($onHand[$row->id] ?? 0);
                $row->asked = $asked->get($row->id);

                return $row;
            });
    }

    public static function categories(Counter $counter)
    {
        return DB::table('ingredients')->where('restaurant_id', $counter->staff->restaurant_id)->where('is_active', true)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category');
    }

    /** What a line shows as its state. */
    public static function state(object $line, ?string $poStatus): string
    {
        return match (true) {
            $line->purchase_order_id === null => $line->status === 'seen' ? 'Seen' : 'Submitted',
            $poStatus === 'received' => 'Received',
            $poStatus === 'draft' => 'In a purchase order',
            default => 'Ordered from supplier',
        };
    }

    public static function lines(Counter $counter, string $date)
    {
        return DB::table('chef_demand_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->leftJoin('purchase_orders as o', fn ($j) => $j->on('o.restaurant_id', '=', 'l.restaurant_id')->on('o.id', '=', 'l.purchase_order_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.branch_id', $counter->branch->id)->where('l.needed_on', $date)
            ->orderBy('i.name')->get(['l.*', 'i.name as ingredient', 'i.base_unit', 'o.status as po_status', 'o.number as po_number']);
    }

    /** Adds, changes or (with an empty quantity) removes the branch's line for an ingredient and date. */
    public static function save(Counter $counter, array $input): void
    {
        abort_unless($counter->can('procurement.order'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $day = self::neededOn($counter, $input['date'] ?? null)->toDateString();
        $ingredient = DB::table('ingredients')->where('restaurant_id', $restaurant)->where('id', $input['ingredient_id'])->where('is_active', true)->first();
        if (! $ingredient) {
            throw ValidationException::withMessages(['ingredient_id' => 'Choose an active ingredient.']);
        }
        $existing = $counter->rows('chef_demand_lines')->where('needed_on', $day)->where('ingredient_id', $ingredient->id)->lockForUpdate()->first();
        if ($existing && $existing->purchase_order_id !== null) {
            throw ValidationException::withMessages(['quantity' => $ingredient->name.' is already in a purchase order. Ask the Supply Chain Manager to change it.']);
        }
        $quantity = trim((string) ($input['quantity'] ?? ''));
        $remarks = filled($input['remarks'] ?? null) ? trim($input['remarks']) : null;
        $log = fn (string $action, ?int $from, ?int $to) => DB::table('chef_demand_log')->insert($counter->scope() + ['ingredient_id' => $ingredient->id, 'needed_on' => $day, 'action' => $action,
            'from_milli' => $from, 'to_milli' => $to, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);

        if ($quantity === '' || (float) $quantity === 0.0) {
            if ($existing) {
                $counter->rows('chef_demand_lines')->where('id', $existing->id)->delete();
                $log('removed', (int) $existing->quantity_milli, null);
                $counter->audit('chef_demand.removed', ['ingredient_id' => $ingredient->id, 'needed_on' => $day]);
            }

            return;
        }
        $milli = Units::milli($quantity, self::unit($ingredient->base_unit), $ingredient->base_unit);
        if ($existing && (int) $existing->quantity_milli === $milli && ($existing->remarks ?? null) === $remarks) {
            return;
        }
        if ($existing) {
            $counter->rows('chef_demand_lines')->where('id', $existing->id)->update(['quantity_milli' => $milli, 'remarks' => $remarks, 'status' => 'submitted', 'seen_at' => null, 'updated_by' => $counter->staff->id, 'updated_at' => now()]);
            $log('changed', (int) $existing->quantity_milli, $milli);
        } else {
            DB::table('chef_demand_lines')->insert($counter->scope() + ['ingredient_id' => $ingredient->id, 'needed_on' => $day, 'quantity_milli' => $milli, 'remarks' => $remarks, 'status' => 'submitted',
                'created_by' => $counter->staff->id, 'updated_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
            $log('created', null, $milli);
        }
        $counter->audit('chef_demand.saved', ['ingredient_id' => $ingredient->id, 'needed_on' => $day, 'quantity_milli' => $milli]);
    }

    // ------------------------------------------------------------------ the Supply Chain Manager's desk

    public static function notices(Counter $counter)
    {
        return DB::table('chef_demand_log as g')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'g.restaurant_id')->on('i.id', '=', 'g.ingredient_id'))
            ->join('staff as s', fn ($j) => $j->on('s.restaurant_id', '=', 'g.restaurant_id')->on('s.id', '=', 'g.created_by'))
            ->where('g.restaurant_id', $counter->staff->restaurant_id)->where('g.branch_id', $counter->branch->id)->whereNull('g.acknowledged_at')
            ->orderByDesc('g.id')->limit(100)->get(['g.*', 'i.name as ingredient', 'i.base_unit', 's.name as by']);
    }

    public static function acknowledge(Counter $counter): void
    {
        abort_unless($counter->can('procurement.request'), 403);
        $counter->rows('chef_demand_log')->whereNull('acknowledged_at')->update(['acknowledged_by' => $counter->staff->id, 'acknowledged_at' => now(), 'updated_at' => now()]);
    }

    /** Open demand (not yet in a purchase order) for a date, merged with stock, the forecast and the supplier of that day. */
    public static function desk(Counter $counter, string $date): array
    {
        $onHand = Stock::onHand($counter);
        $forecast = collect(Forecast::run($counter))->keyBy(fn ($row) => $row['ingredient']->id);
        $suppliers = SupplierPlan::onDate($counter, $date);
        $rows = [];
        $chef = DB::table('chef_demand_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->join('staff as s', fn ($j) => $j->on('s.restaurant_id', '=', 'l.restaurant_id')->on('s.id', '=', 'l.updated_by'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.branch_id', $counter->branch->id)->where('l.needed_on', $date)->whereNull('l.purchase_order_id')
            ->orderBy('i.name')->get(['l.*', 'i.name as ingredient', 'i.base_unit', 's.name as by'])->keyBy('ingredient_id');
        foreach ($forecast as $id => $row) {
            $line = $chef->get($id);
            $suggest = in_array($row['status'], ['order_now', 'stockout', 'reorder_soon'], true) ? (int) $row['quantity'] : 0;
            if (! $line && $suggest === 0) {
                continue;
            }
            $rows[] = ['ingredient' => $row['ingredient'], 'line' => $line, 'on_hand' => (int) ($onHand[$id] ?? 0), 'suggested' => $suggest, 'status' => $row['status'], 'supplier' => $suppliers->get($id)];
        }

        return $rows;
    }

    public static function seen(Counter $counter, string $date): void
    {
        $counter->rows('chef_demand_lines')->where('needed_on', $date)->whereNull('purchase_order_id')->where('status', 'submitted')->update(['status' => 'seen', 'seen_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Turns the chosen demand into purchase order drafts, one per supplier of that day. Source: chef demand, the forecast
     * suggestion, or both (the larger of the two). Drafts of the same supplier and date are added to, never duplicated.
     *
     * @param  array<int,int|string>  $ingredients
     * @return array<int,int> purchase order ids
     */
    public static function makeOrders(Counter $counter, string $date, string $source, array $ingredients): array
    {
        abort_unless($counter->can('procurement.request'), 403);
        $day = self::neededOn($counter, $date)->toDateString();
        $wanted = array_map('intval', $ingredients);
        $rows = collect(self::desk($counter, $day))->filter(fn ($row) => in_array((int) $row['ingredient']->id, $wanted, true));
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['ingredients' => 'Tick at least one ingredient.']);
        }
        $restaurant = $counter->staff->restaurant_id;
        $groups = [];
        $missing = [];
        foreach ($rows as $row) {
            $chef = $row['line'] ? (int) $row['line']->quantity_milli : 0;
            $quantity = match ($source) {
                'chef' => $chef,
                'forecast' => $row['suggested'],
                default => max($chef, $row['suggested']),
            };
            if ($quantity <= 0) {
                continue;
            }
            if (! $row['supplier']) {
                $missing[] = $row['ingredient']->name;

                continue;
            }
            $groups[(int) $row['supplier']->supplier_id][] = [$row, $quantity];
        }
        if ($missing) {
            throw ValidationException::withMessages(['ingredients' => 'No supplier for '.implode(', ', $missing).' on '.$day.'. Add one under Supplier days.']);
        }
        if (! $groups) {
            throw ValidationException::withMessages(['ingredients' => 'Nothing to order from this source for the chosen ingredients.']);
        }
        DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
        $made = [];
        foreach ($groups as $supplier => $items) {
            $po = self::draftFor($counter, $supplier, $day, 'From chef demand and forecast for '.$day);
            foreach ($items as [$row, $quantity]) {
                self::addLine($counter, $po, $supplier, (int) $row['ingredient']->id, $quantity);
                $counter->rows('chef_demand_lines')->where('needed_on', $day)->where('ingredient_id', $row['ingredient']->id)->whereNull('purchase_order_id')
                    ->update(['purchase_order_id' => $po, 'status' => 'in_po', 'updated_at' => now()]);
            }
            $made[] = $po;
        }
        $counter->audit('chef_demand.ordered', ['needed_on' => $day, 'source' => $source, 'purchase_order_ids' => $made]);

        return $made;
    }

    private static function draftFor(Counter $counter, int $supplier, string $day, string $note): int
    {
        $restaurant = $counter->staff->restaurant_id;
        $existing = $counter->rows('purchase_orders')->where('supplier_id', $supplier)->where('status', 'draft')->where('expected_on', $day)->lockForUpdate()->value('id');
        if ($existing) {
            return (int) $existing;
        }
        $number = 'PO-'.str_pad((string) (DB::table('purchase_orders')->where('restaurant_id', $restaurant)->count() + 1), 5, '0', STR_PAD_LEFT);

        return DB::table('purchase_orders')->insertGetId($counter->scope() + ['supplier_id' => $supplier, 'number' => $number, 'status' => 'draft', 'expected_on' => $day, 'note' => $note,
            'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private static function addLine(Counter $counter, int $po, int $supplier, int $ingredient, int $quantity): void
    {
        $price = (int) DB::table('supplier_items')->where('restaurant_id', $counter->staff->restaurant_id)->where('supplier_id', $supplier)->where('ingredient_id', $ingredient)->value('price_minor');
        $line = $counter->rows('purchase_order_lines')->where('purchase_order_id', $po)->where('ingredient_id', $ingredient)->first();
        if ($line) {
            $counter->rows('purchase_order_lines')->where('id', $line->id)->update(['ordered_milli' => max((int) $line->ordered_milli, $quantity), 'updated_at' => now()]);

            return;
        }
        DB::table('purchase_order_lines')->insert($counter->scope() + ['purchase_order_id' => $po, 'ingredient_id' => $ingredient, 'ordered_milli' => $quantity, 'price_minor' => $price, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Moves one draft order line to another supplier (price and lead time follow). The reason is kept in the audit trail. */
    public static function changeSupplier(Counter $counter, int $line, int $supplier, string $reason): int
    {
        abort_unless($counter->can('procurement.request'), 403);
        if (mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['reason' => 'Write why the supplier is changed.']);
        }
        $row = $counter->rows('purchase_order_lines')->where('id', $line)->lockForUpdate()->firstOrFail();
        $po = $counter->rows('purchase_orders')->where('id', $row->purchase_order_id)->lockForUpdate()->firstOrFail();
        abort_unless($po->status === 'draft', 409, 'Only a draft order can change supplier.');
        if ((int) $po->supplier_id === $supplier) {
            return (int) $po->id;
        }
        $item = DB::table('supplier_items as s')->join('suppliers as p', fn ($j) => $j->on('p.restaurant_id', '=', 's.restaurant_id')->on('p.id', '=', 's.supplier_id'))
            ->where('s.restaurant_id', $counter->staff->restaurant_id)->where('s.supplier_id', $supplier)->where('s.ingredient_id', $row->ingredient_id)->where('p.is_active', true)->first(['s.*']);
        if (! $item) {
            throw ValidationException::withMessages(['supplier_id' => 'That supplier does not list this ingredient.']);
        }
        $day = $po->expected_on ?? $counter->businessDate();
        $target = self::draftFor($counter, $supplier, $day, 'Supplier changed: '.trim($reason));
        $counter->rows('purchase_order_lines')->where('id', $row->id)->delete();
        self::addLine($counter, $target, $supplier, (int) $row->ingredient_id, (int) $row->ordered_milli);
        $counter->rows('chef_demand_lines')->where('purchase_order_id', $po->id)->where('ingredient_id', $row->ingredient_id)->update(['purchase_order_id' => $target, 'updated_at' => now()]);
        if (! $counter->rows('purchase_order_lines')->where('purchase_order_id', $po->id)->exists()) {
            $counter->rows('purchase_orders')->where('id', $po->id)->delete();
        }
        $counter->audit('purchase_order.supplier_changed', ['ingredient_id' => (int) $row->ingredient_id, 'from_supplier_id' => (int) $po->supplier_id, 'to_supplier_id' => $supplier, 'reason' => trim($reason), 'purchase_order_id' => $target]);

        return $target;
    }

    /** A cancelled order lets go of its chef lines so the Supply Chain Manager can order them again. */
    public static function release(Counter $counter, int $po): void
    {
        $counter->rows('chef_demand_lines')->where('purchase_order_id', $po)->update(['purchase_order_id' => null, 'status' => 'seen', 'updated_at' => now()]);
    }
}
