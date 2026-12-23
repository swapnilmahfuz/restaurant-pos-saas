<?php

namespace App\Domain\Inventory;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ingredients and the append-only stock ledger of a branch. Stock on hand is the sum of the ledger. Stock may go negative
 * (a sale is never blocked) and is then flagged for a count. Receipts, waste and corrections are idempotent through a request key.
 */
final class Stock
{
    public const WASTE = ['spoiled' => 'Spoiled or expired', 'spilled' => 'Spilled or dropped', 'prep' => 'Preparation loss', 'staff' => 'Staff meal', 'other' => 'Other'];

    public static function ingredients(Counter $counter, bool $activeOnly = false)
    {
        return DB::table('ingredients')->where('restaurant_id', $counter->staff->restaurant_id)->when($activeOnly, fn ($q) => $q->where('is_active', true))->orderBy('name')->get();
    }

    public static function find(Counter $counter, int|string $id): object
    {
        return DB::table('ingredients')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->firstOrFail();
    }

    /** @return array<int,int> ingredient id => thousandths on hand in this branch */
    public static function onHand(Counter $counter): array
    {
        return $counter->rows('stock_movements')->groupBy('ingredient_id')->selectRaw('ingredient_id, SUM(quantity_milli) as total')->pluck('total', 'ingredient_id')->map(fn ($v) => (int) $v)->all();
    }

    public static function saveIngredient(Counter $counter, ?int $id, array $input): int
    {
        abort_unless($counter->can('inventory.ingredients'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $name = trim(preg_replace('/\s+/', ' ', $input['name']));
        $cost = Money::minor($input['cost'] ?? '0');
        $duplicate = DB::table('ingredients')->where('restaurant_id', $restaurant)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'An ingredient with this name already exists.']);
        }
        if ($id === null) {
            $id = DB::table('ingredients')->insertGetId(['restaurant_id' => $restaurant, 'name' => $name, 'base_unit' => $input['base_unit'], 'cost_minor' => $cost, 'category' => filled($input['category'] ?? null) ? trim($input['category']) : null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $counter->audit('ingredient.created', ['ingredient_id' => $id, 'name' => $name, 'base_unit' => $input['base_unit'], 'cost_minor' => $cost]);

            return $id;
        }
        $row = DB::table('ingredients')->where('restaurant_id', $restaurant)->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($row->base_unit !== $input['base_unit'] && (DB::table('stock_movements')->where('restaurant_id', $restaurant)->where('ingredient_id', $id)->exists()
            || DB::table('recipe_lines')->where('restaurant_id', $restaurant)->where('ingredient_id', $id)->exists())) {
            throw ValidationException::withMessages(['base_unit' => 'The unit cannot change once the ingredient is in a recipe or has stock movements.']);
        }
        DB::table('ingredients')->where('restaurant_id', $restaurant)->where('id', $id)->update([
            'name' => $name, 'base_unit' => $input['base_unit'], 'cost_minor' => $cost, 'category' => filled($input['category'] ?? null) ? trim($input['category']) : null, 'is_active' => (bool) ($input['is_active'] ?? true), 'updated_at' => now(),
        ]);
        $counter->audit('ingredient.updated', ['ingredient_id' => $id, 'name' => $name, 'previous_cost_minor' => (int) $row->cost_minor, 'cost_minor' => $cost, 'is_active' => (bool) ($input['is_active'] ?? true)]);

        return $id;
    }

    /** Stock received. Increases stock; the optional cost per kg/l/pc is kept on the movement as history (standard cost is unchanged). */
    public static function receive(Counter $counter, array $input): void
    {
        abort_unless($counter->can('inventory.receive'), 403);
        $ingredient = self::find($counter, $input['ingredient_id']);
        $milli = Units::milli($input['quantity'], $input['unit'], $ingredient->base_unit);
        $cost = filled($input['unit_cost'] ?? null) ? Money::minor($input['unit_cost']) : (int) $ingredient->cost_minor;
        self::post($counter, $ingredient, 'receipt', $milli, $cost, null, $input['reference'] ?? null, $input['key']);
    }

    public static function waste(Counter $counter, array $input): void
    {
        abort_unless($counter->can('inventory.adjust'), 403);
        $ingredient = self::find($counter, $input['ingredient_id']);
        $milli = Units::milli($input['quantity'], $input['unit'], $ingredient->base_unit);
        $reason = self::WASTE[$input['category'] ?? ''] ?? throw ValidationException::withMessages(['category' => 'Choose a waste reason.']);
        $note = filled($input['note'] ?? null) ? ': '.trim($input['note']) : '';
        self::post($counter, $ingredient, 'waste', -$milli, (int) $ingredient->cost_minor, $reason.$note, null, $input['key']);
    }

    /** A physical count: the ledger gets the difference between what was counted and what the ledger says. */
    public static function count(Counter $counter, array $input): void
    {
        abort_unless($counter->can('inventory.adjust'), 403);
        $ingredient = self::find($counter, $input['ingredient_id']);
        $counted = Units::milli($input['quantity'], $input['unit'], $ingredient->base_unit, 'quantity', true);
        if (blank($input['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Write the reason for the correction.']);
        }
        $current = (int) $counter->rows('stock_movements')->where('ingredient_id', $ingredient->id)->sum('quantity_milli');
        if ($counted === $current) {
            throw ValidationException::withMessages(['quantity' => 'The count matches the ledger. Nothing to correct.']);
        }
        self::post($counter, $ingredient, 'correction', $counted - $current, (int) $ingredient->cost_minor, trim($input['reason']), null, $input['key']);
    }

    private static function post(Counter $counter, object $ingredient, string $kind, int $milli, int $cost, ?string $reason, ?string $reference, string $key): void
    {
        $key = strtolower($key);
        if ($counter->rows('stock_movements')->where('request_key', $key)->exists()) {
            return;   // the same form was sent twice
        }
        abort_unless($ingredient->is_active || $kind !== 'receipt', 409, 'This ingredient is switched off.');
        DB::table('stock_movements')->insert($counter->scope() + [
            'ingredient_id' => $ingredient->id, 'kind' => $kind, 'quantity_milli' => $milli, 'unit_cost_minor' => $cost,
            'reason' => $reason, 'reference' => $reference, 'request_key' => $key, 'staff_id' => $counter->staff->id, 'created_at' => now(),
        ]);
        $counter->audit('stock.'.$kind, ['ingredient_id' => $ingredient->id, 'quantity_milli' => $milli, 'reason' => $reason]);
    }

    public static function ledger(Counter $counter, ?int $ingredient)
    {
        return DB::table('stock_movements as m')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'm.restaurant_id')->on('i.id', '=', 'm.ingredient_id'))
            ->leftJoin('staff as s', fn ($j) => $j->on('s.restaurant_id', '=', 'm.restaurant_id')->on('s.id', '=', 'm.staff_id'))
            ->where('m.restaurant_id', $counter->staff->restaurant_id)->where('m.branch_id', $counter->branch->id)
            ->when($ingredient, fn ($q) => $q->where('m.ingredient_id', $ingredient))
            ->orderByDesc('m.id')->select('m.*', 'i.name as ingredient', 'i.base_unit', 's.name as staff_name');
    }
}
