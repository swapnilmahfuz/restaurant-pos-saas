<?php

namespace App\Domain\Procurement;

use App\Domain\Pos\Counter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who supplies an ingredient on a given date. A branch rule that covers the day of the month wins, then a restaurant
 * rule, then the preferred supplier. Ranges are days of the month (1 to 31; 31 covers the end of shorter months too).
 */
final class SupplierPlan
{
    /** The supplier item (with its supplier name) that serves each ingredient on this date: ingredient id => row. */
    public static function onDate(Counter $counter, Carbon|string $date): Collection
    {
        $day = (int) Carbon::parse($date)->format('j');
        $result = Suppliers::preferred($counter);
        $restaurant = $counter->staff->restaurant_id;
        $ranges = DB::table('supplier_ranges')->where('restaurant_id', $restaurant)->where('day_from', '<=', $day)->where('day_to', '>=', $day)
            ->where(fn ($scope) => $scope->whereNull('branch_id')->orWhere('branch_id', $counter->branch->id))->get();
        // a branch rule beats a restaurant rule for the same ingredient
        foreach ($ranges->sortBy(fn ($row) => $row->branch_id === null ? 0 : 1) as $range) {
            $item = DB::table('supplier_items as s')->join('suppliers as p', fn ($j) => $j->on('p.restaurant_id', '=', 's.restaurant_id')->on('p.id', '=', 's.supplier_id'))
                ->where('s.restaurant_id', $restaurant)->where('s.supplier_id', $range->supplier_id)->where('s.ingredient_id', $range->ingredient_id)->where('p.is_active', true)
                ->first(['s.*', 'p.name as supplier']);
            if ($item) {
                $result->put($range->ingredient_id, $item);
            }
        }

        return $result;
    }

    /** The rules of one ingredient that apply to this branch (its own and the restaurant's), with supplier names. */
    public static function rules(Counter $counter, int $ingredient)
    {
        return DB::table('supplier_ranges as r')->join('suppliers as p', fn ($j) => $j->on('p.restaurant_id', '=', 'r.restaurant_id')->on('p.id', '=', 'r.supplier_id'))
            ->where('r.restaurant_id', $counter->staff->restaurant_id)->where('r.ingredient_id', $ingredient)
            ->where(fn ($scope) => $scope->whereNull('r.branch_id')->orWhere('r.branch_id', $counter->branch->id))
            ->orderByRaw('r.branch_id is null')->orderBy('r.day_from')->get(['r.*', 'p.name as supplier']);
    }

    /** The suppliers that list this ingredient (only these can be given days). */
    public static function suppliersOf(Counter $counter, int $ingredient)
    {
        return DB::table('supplier_items as s')->join('suppliers as p', fn ($j) => $j->on('p.restaurant_id', '=', 's.restaurant_id')->on('p.id', '=', 's.supplier_id'))
            ->where('s.restaurant_id', $counter->staff->restaurant_id)->where('s.ingredient_id', $ingredient)->where('p.is_active', true)->orderBy('p.name')
            ->get(['p.id', 'p.name', 's.price_minor', 's.lead_days', 's.preferred_for']);
    }

    public static function save(Counter $counter, array $input): int
    {
        abort_unless($counter->can('procurement.suppliers'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $ingredient = (int) $input['ingredient_id'];
        $from = (int) $input['day_from'];
        $to = (int) $input['day_to'];
        $branchWide = ($input['scope'] ?? 'branch') === 'restaurant';
        if ($from < 1 || $to > 31 || $from > $to) {
            throw ValidationException::withMessages(['day_from' => 'Choose days from 1 to 31, with the first day not after the last.']);
        }
        $item = DB::table('supplier_items')->where('restaurant_id', $restaurant)->where('supplier_id', $input['supplier_id'])->where('ingredient_id', $ingredient)->first();
        if (! $item) {
            throw ValidationException::withMessages(['supplier_id' => 'This supplier does not list this ingredient yet. Add it on the supplier page first.']);
        }
        if ($branchWide && ! in_array($counter->staff->role, ['owner', 'procurement'], true)) {
            throw ValidationException::withMessages(['scope' => 'Only the owner or the Supply Chain Manager can set rules for the whole restaurant.']);
        }
        $branchId = $branchWide ? null : $counter->branch->id;
        $overlap = DB::table('supplier_ranges')->where('restaurant_id', $restaurant)->where('ingredient_id', $ingredient)
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
            ->where('day_from', '<=', $to)->where('day_to', '>=', $from)->first();
        if ($overlap) {
            throw ValidationException::withMessages(['day_from' => "These days overlap days {$overlap->day_from} to {$overlap->day_to} that already have a supplier. Remove that rule first."]);
        }
        $id = DB::table('supplier_ranges')->insertGetId(['restaurant_id' => $restaurant, 'branch_id' => $branchId, 'ingredient_id' => $ingredient, 'supplier_id' => (int) $input['supplier_id'],
            'day_from' => $from, 'day_to' => $to, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        $counter->audit('supplier_range.saved', ['range_id' => $id, 'ingredient_id' => $ingredient, 'supplier_id' => (int) $input['supplier_id'], 'day_from' => $from, 'day_to' => $to, 'whole_restaurant' => $branchWide]);

        return $id;
    }

    public static function remove(Counter $counter, int $id): void
    {
        abort_unless($counter->can('procurement.suppliers'), 403);
        $row = DB::table('supplier_ranges')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)
            ->where(fn ($scope) => $scope->whereNull('branch_id')->orWhere('branch_id', $counter->branch->id))->firstOrFail();
        if ($row->branch_id === null && ! in_array($counter->staff->role, ['owner', 'procurement'], true)) {
            abort(403);
        }
        DB::table('supplier_ranges')->where('id', $row->id)->delete();
        $counter->audit('supplier_range.removed', ['range_id' => $row->id, 'ingredient_id' => $row->ingredient_id, 'supplier_id' => $row->supplier_id, 'day_from' => $row->day_from, 'day_to' => $row->day_to]);
    }
}
