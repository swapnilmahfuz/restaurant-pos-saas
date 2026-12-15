<?php

namespace App\Domain\Inventory;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\DB;

/**
 * Posts recipe consumption to the stock ledger exactly once per order, at the trigger the owner picked for the branch
 * (decision D41; "none" until chosen). A unique key on (order, ingredient, kind) makes a second post impossible, and a cancelled
 * order that already consumed stock gets an audited reversal. Refunds do not reverse stock (the food was made; decision D42).
 * Orders only exist once staff accepted them, so pending or rejected guest requests never reach this code.
 */
final class Consumption
{
    public const TRIGGERS = ['none' => 'Do not post consumption', 'preparing' => 'When the kitchen first marks the order (it goes straight to ready)', 'ready' => 'When the kitchen marks it ready', 'settled' => 'When the bill is paid'];

    /** Called after an order reaches a trigger point. Safe to call again. */
    public static function post(Counter $counter, int $order, string $trigger): void
    {
        if (($counter->branch->inventory_trigger ?? 'none') !== $trigger || ! self::enabled($counter)) {
            return;
        }
        $row = $counter->rows('pos_orders')->where('id', $order)->where('status', 'accepted')->first();
        if (! $row || $counter->rows('stock_movements')->where('order_id', $order)->where('kind', 'consumption')->exists()) {
            return;
        }
        $restaurant = $counter->staff->restaurant_id;
        $totals = [];
        $versions = [];
        $missing = [];
        foreach ($counter->rows('pos_order_lines')->where('order_id', $order)->get() as $line) {
            $recipe = DB::table('recipes')->where('restaurant_id', $restaurant)->where('product_id', $line->product_id)->where('kind', 'dish')->where('is_active', true)->first();
            $version = $recipe ? Recipes::active($restaurant, $counter->branch->id, (int) $recipe->id) : null;
            if (! $version) {
                $missing[$line->product_id] = $line->product_name;

                continue;
            }
            $versions[$version->id] = true;
            foreach (Recipes::perPortion($restaurant, $counter->branch->id, $version) as $ingredient => $fraction) {
                $amount = Units::mul($fraction, [(int) $line->quantity, 1]);
                $totals[$ingredient] = isset($totals[$ingredient]) ? Units::add($totals[$ingredient], $amount) : $amount;
            }
        }
        if ($totals) {
            $costs = DB::table('ingredients')->where('restaurant_id', $restaurant)->whereIn('id', array_keys($totals))->pluck('cost_minor', 'id');
            foreach ($totals as $ingredient => $fraction) {
                $milli = Units::round($fraction);
                if ($milli > 0) {
                    DB::table('stock_movements')->insert($counter->scope() + [
                        'ingredient_id' => $ingredient, 'kind' => 'consumption', 'quantity_milli' => -$milli, 'unit_cost_minor' => (int) $costs[$ingredient],
                        'order_id' => $order, 'recipe_version_id' => count($versions) === 1 ? array_key_first($versions) : null, 'staff_id' => $counter->staff->id, 'created_at' => now(),
                    ]);
                }
            }
            $counter->audit('stock.consumed', ['order_id' => $order, 'trigger' => $trigger, 'recipe_versions' => array_keys($versions)]);
        }
        if ($missing) {
            $counter->audit('stock.no_recipe', ['order_id' => $order, 'products' => $missing]);
        }
    }

    /** Settlement trigger: every accepted order of the bill. */
    public static function forBill(Counter $counter, int $bill, string $trigger): void
    {
        foreach ($counter->rows('pos_orders')->where('bill_id', $bill)->where('status', 'accepted')->orderBy('id')->pluck('id') as $order) {
            self::post($counter, (int) $order, $trigger);
        }
    }

    /** Puts back what was consumed for orders that are being cancelled. Orders that never consumed anything are untouched. */
    public static function reverse(Counter $counter, array $orders, string $reason): void
    {
        foreach ($orders as $order) {
            if ($counter->rows('stock_movements')->where('order_id', $order)->where('kind', 'reversal')->exists()) {
                continue;
            }
            $moves = $counter->rows('stock_movements')->where('order_id', $order)->where('kind', 'consumption')->get();
            foreach ($moves as $move) {
                DB::table('stock_movements')->insert($counter->scope() + [
                    'ingredient_id' => $move->ingredient_id, 'kind' => 'reversal', 'quantity_milli' => -$move->quantity_milli, 'unit_cost_minor' => $move->unit_cost_minor,
                    'reason' => $reason, 'order_id' => $order, 'recipe_version_id' => $move->recipe_version_id, 'staff_id' => $counter->staff->id, 'created_at' => now(),
                ]);
            }
            if ($moves->isNotEmpty()) {
                $counter->audit('stock.reversed', ['order_id' => $order, 'reason' => $reason]);
            }
        }
    }

    private static function enabled(Counter $counter): bool
    {
        return app(ModuleAccess::class)->branchHasModule($counter->staff->restaurant_id, $counter->branch->id, 'inventory');
    }
}
