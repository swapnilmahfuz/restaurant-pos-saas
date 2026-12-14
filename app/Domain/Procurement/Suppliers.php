<?php

namespace App\Domain\Procurement;

use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Suppliers, what each supplies (price, lead time, package size and minimum) and the per-branch safety buffer. */
final class Suppliers
{
    private static function r(Counter $counter, string $table)
    {
        return DB::table($table)->where('restaurant_id', $counter->staff->restaurant_id);
    }

    public static function all(Counter $counter)
    {
        return self::r($counter, 'suppliers')->orderBy('name')->get();
    }

    public static function find(Counter $counter, int|string $id): object
    {
        return self::r($counter, 'suppliers')->where('id', $id)->firstOrFail();
    }

    public static function items(Counter $counter, int $supplier)
    {
        return DB::table('supplier_items as s')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 's.restaurant_id')->on('i.id', '=', 's.ingredient_id'))
            ->where('s.restaurant_id', $counter->staff->restaurant_id)->where('s.supplier_id', $supplier)->orderBy('i.name')->get(['s.*', 'i.name as ingredient', 'i.base_unit']);
    }

    public static function save(Counter $counter, ?int $id, array $input): int
    {
        abort_unless($counter->can('procurement.suppliers'), 403);
        $name = trim(preg_replace('/\s+/', ' ', $input['name']));
        if (self::r($counter, 'suppliers')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw ValidationException::withMessages(['name' => 'A supplier with this name already exists.']);
        }
        $values = ['name' => $name, 'phone' => filled($input['phone'] ?? null) ? trim($input['phone']) : null, 'notes' => filled($input['notes'] ?? null) ? trim($input['notes']) : null, 'is_active' => (bool) ($input['is_active'] ?? true), 'updated_at' => now()];
        if ($id === null) {
            $id = DB::table('suppliers')->insertGetId(['restaurant_id' => $counter->staff->restaurant_id, 'created_at' => now()] + $values);
            $counter->audit('supplier.created', ['supplier_id' => $id, 'name' => $name]);
        } else {
            self::r($counter, 'suppliers')->where('id', $id)->firstOrFail();
            self::r($counter, 'suppliers')->where('id', $id)->update($values);
            $counter->audit('supplier.updated', ['supplier_id' => $id, 'name' => $name, 'is_active' => $values['is_active']]);
        }

        return $id;
    }

    /**
     * Adds or changes what a supplier supplies. Returns how many ingredients at this branch now need ordering sooner,
     * because a lead-time or preferred-supplier change moves reorder warnings (the warnings themselves are always recomputed live).
     */
    public static function saveItem(Counter $counter, int $supplier, array $input): int
    {
        abort_unless($counter->can('procurement.suppliers'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $sup = self::r($counter, 'suppliers')->where('id', $supplier)->lockForUpdate()->firstOrFail();
        $ingredient = self::r($counter, 'ingredients')->where('id', $input['ingredient_id'])->where('is_active', true)->first();
        if (! $ingredient) {
            throw ValidationException::withMessages(['ingredient_id' => 'Choose an active ingredient.']);
        }
        $pack = Units::milli($input['pack'], $input['pack_unit'], $ingredient->base_unit, 'pack');
        $before = Forecast::ranks($counter);
        $row = self::r($counter, 'supplier_items')->where('supplier_id', $supplier)->where('ingredient_id', $ingredient->id)->first();
        $values = ['lead_days' => (int) $input['lead_days'], 'pack_milli' => $pack, 'min_packs' => (int) $input['min_packs'], 'price_minor' => Money::minor($input['price'] ?? '0'), 'updated_at' => now()];
        $preferred = (bool) ($input['preferred'] ?? false);
        if ($preferred) {
            self::r($counter, 'supplier_items')->where('ingredient_id', $ingredient->id)->update(['preferred_for' => null]);
            $values['preferred_for'] = $ingredient->id;
        } elseif ($row && $row->preferred_for !== null) {
            $values['preferred_for'] = null;
        }
        if ($row) {
            self::r($counter, 'supplier_items')->where('id', $row->id)->update($values);
        } else {
            DB::table('supplier_items')->insert(['restaurant_id' => $restaurant, 'supplier_id' => $sup->id, 'ingredient_id' => $ingredient->id, 'created_at' => now()] + $values);
        }
        $after = Forecast::ranks($counter);
        $sooner = count(array_filter($after, fn ($rank, $id) => $rank > ($before[$id] ?? 0), ARRAY_FILTER_USE_BOTH));
        $counter->audit('supplier_item.saved', ['supplier_id' => $sup->id, 'ingredient_id' => $ingredient->id, 'previous_lead_days' => $row?->lead_days, 'lead_days' => $values['lead_days'], 'preferred' => $preferred, 'warnings_now_sooner' => $sooner]);

        return $sooner;
    }

    public static function saveSafety(Counter $counter, int $ingredient, string $quantity, string $unit): void
    {
        abort_unless($counter->can('procurement.suppliers'), 403);
        $row = self::r($counter, 'ingredients')->where('id', $ingredient)->firstOrFail();
        $milli = Units::milli($quantity, $unit, $row->base_unit, 'safety', true);
        $existing = $counter->rows('branch_ingredient_settings')->where('ingredient_id', $ingredient)->exists();
        if ($existing) {
            $counter->rows('branch_ingredient_settings')->where('ingredient_id', $ingredient)->update(['safety_milli' => $milli, 'updated_at' => now()]);
        } else {
            DB::table('branch_ingredient_settings')->insert($counter->scope() + ['ingredient_id' => $ingredient, 'safety_milli' => $milli, 'created_at' => now(), 'updated_at' => now()]);
        }
        $counter->audit('safety_buffer.saved', ['ingredient_id' => $ingredient, 'safety_milli' => $milli]);
    }

    /** Preferred supplier item per ingredient: ingredient id => row with supplier name. */
    public static function preferred(Counter $counter)
    {
        return DB::table('supplier_items as s')->join('suppliers as p', fn ($j) => $j->on('p.restaurant_id', '=', 's.restaurant_id')->on('p.id', '=', 's.supplier_id'))
            ->where('s.restaurant_id', $counter->staff->restaurant_id)->whereNotNull('s.preferred_for')->where('p.is_active', true)->get(['s.*', 'p.name as supplier'])->keyBy('ingredient_id');
    }
}
