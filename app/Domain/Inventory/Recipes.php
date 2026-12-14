<?php

namespace App\Domain\Inventory;

use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Versioned recipes. Chefs draft, managers or owners approve; an approved version never changes (a newer version retires it),
 * so past consumption always points at the exact version used. A version may apply to one branch or to all of them; a branch
 * version wins for that branch. Prep items (sauces, doughs) can be used as lines of other recipes.
 */
final class Recipes
{
    public const MAX_DEPTH = 5;

    public const STATUS = ['draft' => 'Draft', 'pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'retired' => 'Replaced'];

    private static function r(Counter $counter, string $table)
    {
        return DB::table($table)->where('restaurant_id', $counter->staff->restaurant_id);
    }

    public static function find(Counter $counter, int|string $id): object
    {
        return self::r($counter, 'recipes')->where('id', $id)->firstOrFail();
    }

    /** A version this branch may see: its own branch versions and the all-branch ones. */
    public static function version(Counter $counter, int|string $id, bool $lock = false): object
    {
        $query = self::r($counter, 'recipe_versions')->where('id', $id)->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $counter->branch->id));

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public static function versions(Counter $counter, int $recipe)
    {
        return self::r($counter, 'recipe_versions')->where('recipe_id', $recipe)->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $counter->branch->id))->orderByDesc('version_no')->get();
    }

    public static function lines(Counter $counter, int $version)
    {
        return DB::table('recipe_lines as l')->leftJoin('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->leftJoin('recipes as r', fn ($j) => $j->on('r.restaurant_id', '=', 'l.restaurant_id')->on('r.id', '=', 'l.sub_recipe_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.version_id', $version)->orderBy('l.id')
            ->get(['l.*', 'i.name as ingredient', 'i.base_unit as ingredient_unit', 'r.name as sub_name', 'r.yield_unit as sub_unit']);
    }

    /** The approved version used for a recipe at a branch: the branch's own, else the all-branch one. */
    public static function active(int $restaurant, int $branch, int $recipe): ?object
    {
        $approved = DB::table('recipe_versions')->where('restaurant_id', $restaurant)->where('recipe_id', $recipe)->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch))->orderByRaw('branch_id IS NULL')->orderByDesc('version_no')->first();

        return $approved;
    }

    public static function create(Counter $counter, array $input): int
    {
        abort_unless($counter->can('inventory.recipes'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $name = trim(preg_replace('/\s+/', ' ', $input['name']));
        if (self::r($counter, 'recipes')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'A recipe with this name already exists.']);
        }
        if ($input['kind'] === 'dish') {
            $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->whereNull('deleted_at')->where('id', $input['product_id'] ?? 0)->first();
            if (! $product) {
                throw ValidationException::withMessages(['product_id' => 'Choose a menu item.']);
            }
            if (self::r($counter, 'recipes')->where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages(['product_id' => 'This menu item already has a recipe. Add a new version to it instead.']);
            }
            $values = ['kind' => 'dish', 'product_id' => $product->id, 'yield_unit' => 'portion'];
        } else {
            $values = ['kind' => 'prep', 'product_id' => null, 'yield_unit' => $input['yield_unit'] ?? ''];
            if (! array_key_exists($values['yield_unit'], Units::BASES)) {
                throw ValidationException::withMessages(['yield_unit' => 'Choose g, ml or pc.']);
            }
        }
        $id = DB::table('recipes')->insertGetId(['restaurant_id' => $restaurant, 'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()] + $values);
        $counter->audit('recipe.created', ['recipe_id' => $id, 'name' => $name, 'kind' => $values['kind']]);
        self::newVersion($counter, $id, null, (bool) ($input['all_branches'] ?? false));

        return $id;
    }

    /** Starts a draft, copying the lines of another version when given. Only one draft or pending version per recipe and scope. */
    public static function newVersion(Counter $counter, int $recipe, ?int $copyFrom, bool $allBranches): int
    {
        abort_unless($counter->can('inventory.recipes'), 403);
        $row = self::r($counter, 'recipes')->where('id', $recipe)->lockForUpdate()->firstOrFail();
        $branch = $allBranches ? null : $counter->branch->id;
        abort_if($allBranches && ! $counter->manages(), 403, 'Only an owner or manager can write a version for all branches.');
        $open = self::r($counter, 'recipe_versions')->where('recipe_id', $recipe)->whereIn('status', ['draft', 'pending'])->where(fn ($q) => $branch === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branch));
        abort_if($open->exists(), 409, 'There is already a draft or a version waiting for approval for this scope.');
        $source = $copyFrom ? self::version($counter, $copyFrom) : null;
        abort_if($source && (int) $source->recipe_id !== $recipe, 404);
        $number = (int) self::r($counter, 'recipe_versions')->where('recipe_id', $recipe)->max('version_no') + 1;
        $id = DB::table('recipe_versions')->insertGetId([
            'restaurant_id' => $counter->staff->restaurant_id, 'recipe_id' => $recipe, 'branch_id' => $branch, 'version_no' => $number, 'status' => 'draft',
            'yield_milli' => $source?->yield_milli ?? 1000, 'waste_bp' => $source?->waste_bp ?? 0, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($source) {
            foreach (self::lines($counter, $source->id) as $line) {
                DB::table('recipe_lines')->insert(['restaurant_id' => $line->restaurant_id, 'version_id' => $id, 'ingredient_id' => $line->ingredient_id, 'sub_recipe_id' => $line->sub_recipe_id, 'quantity_milli' => $line->quantity_milli, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $counter->audit('recipe.version_started', ['recipe_id' => $recipe, 'version_id' => $id, 'version_no' => $number, 'branch_id' => $branch, 'copied_from' => $source?->id]);

        return $id;
    }

    private static function draft(Counter $counter, int $version): object
    {
        abort_unless($counter->can('inventory.recipes'), 403);
        $row = self::version($counter, $version, true);
        abort_unless($row->status === 'draft', 409, 'Only a draft can be changed. Start a new version instead.');

        return $row;
    }

    public static function saveHeader(Counter $counter, int $version, array $input): void
    {
        $row = self::draft($counter, $version);
        $recipe = self::find($counter, $row->recipe_id);
        $unit = $recipe->kind === 'dish' ? 'pc' : $recipe->yield_unit;
        $yield = Units::milli($input['yield'], $input['yield_unit'] ?? $unit, $unit, 'yield');
        if (! preg_match('/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/', trim($input['waste'] ?? '0'))) {
            throw ValidationException::withMessages(['waste' => 'Waste allowance is a percentage from 0 to 100.']);
        }
        $waste = (int) round((float) ($input['waste'] ?? 0) * 100);
        DB::table('recipe_versions')->where('restaurant_id', $row->restaurant_id)->where('id', $row->id)->update([
            'yield_milli' => $yield, 'waste_bp' => $waste, 'note' => filled($input['note'] ?? null) ? trim($input['note']) : null, 'updated_at' => now(),
        ]);
    }

    public static function addLine(Counter $counter, int $version, array $input): void
    {
        $row = self::draft($counter, $version);
        $restaurant = $counter->staff->restaurant_id;
        if (($input['source'] ?? '') === 'prep') {
            $sub = DB::table('recipes')->where('restaurant_id', $restaurant)->where('kind', 'prep')->where('is_active', true)->where('id', $input['sub_recipe_id'] ?? 0)->first();
            if (! $sub || (int) $sub->id === (int) $row->recipe_id || self::reaches($restaurant, (int) $sub->id, (int) $row->recipe_id, 0)) {
                throw ValidationException::withMessages(['sub_recipe_id' => 'Choose a prep item that does not use this recipe itself.']);
            }
            $milli = Units::milli($input['quantity'], $input['unit'], $sub->yield_unit);
            $key = ['sub_recipe_id' => $sub->id];
        } else {
            $ingredient = DB::table('ingredients')->where('restaurant_id', $restaurant)->where('is_active', true)->where('id', $input['ingredient_id'] ?? 0)->first();
            if (! $ingredient) {
                throw ValidationException::withMessages(['ingredient_id' => 'Choose an active ingredient.']);
            }
            $milli = Units::milli($input['quantity'], $input['unit'], $ingredient->base_unit);
            $key = ['ingredient_id' => $ingredient->id];
        }
        if (DB::table('recipe_lines')->where('restaurant_id', $restaurant)->where('version_id', $row->id)->where($key)->exists()) {
            throw ValidationException::withMessages(['quantity' => 'This item is already in the recipe. Remove it first to change the quantity.']);
        }
        DB::table('recipe_lines')->insert(['restaurant_id' => $restaurant, 'version_id' => $row->id, 'quantity_milli' => $milli, 'created_at' => now(), 'updated_at' => now()] + $key);
        DB::table('recipe_versions')->where('restaurant_id', $restaurant)->where('id', $row->id)->update(['updated_at' => now()]);
    }

    public static function removeLine(Counter $counter, int $version, int $line): void
    {
        $row = self::draft($counter, $version);
        DB::table('recipe_lines')->where('restaurant_id', $row->restaurant_id)->where('version_id', $row->id)->where('id', $line)->delete();
    }

    /** Does recipe $from (through any version, in any state) use recipe $target? Guards against loops. */
    private static function reaches(int $restaurant, int $from, int $target, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return true;
        }
        $subs = DB::table('recipe_lines as l')->join('recipe_versions as v', fn ($j) => $j->on('v.restaurant_id', '=', 'l.restaurant_id')->on('v.id', '=', 'l.version_id'))
            ->where('l.restaurant_id', $restaurant)->where('v.recipe_id', $from)->whereNotNull('l.sub_recipe_id')->distinct()->pluck('l.sub_recipe_id');
        foreach ($subs as $sub) {
            if ((int) $sub === $target || self::reaches($restaurant, (int) $sub, $target, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    public static function submit(Counter $counter, int $version): void
    {
        $row = self::draft($counter, $version);
        abort_unless(DB::table('recipe_lines')->where('restaurant_id', $row->restaurant_id)->where('version_id', $row->id)->exists(), 422, 'Add at least one ingredient first.');
        self::batch($counter->staff->restaurant_id, $counter->branch->id, $row);   // proves every sub-recipe resolves
        DB::table('recipe_versions')->where('restaurant_id', $row->restaurant_id)->where('id', $row->id)->update(['status' => 'pending', 'submitted_at' => now(), 'updated_at' => now()]);
        $counter->audit('recipe.submitted', ['version_id' => $row->id]);
    }

    public static function decide(Counter $counter, int $version, bool $approve, ?string $note): void
    {
        abort_unless($counter->can('inventory.approve'), 403);
        $row = self::version($counter, $version, true);
        abort_unless($row->status === 'pending', 409, 'This version is not waiting for approval.');
        if (! $approve && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Write why the version is rejected.']);
        }
        if ($approve) {
            self::batch($counter->staff->restaurant_id, $counter->branch->id, $row);
            self::r($counter, 'recipe_versions')->where('recipe_id', $row->recipe_id)->where('status', 'approved')
                ->where(fn ($q) => $row->branch_id === null ? $q->whereNull('branch_id') : $q->where('branch_id', $row->branch_id))->update(['status' => 'retired', 'updated_at' => now()]);
        }
        self::r($counter, 'recipe_versions')->where('id', $row->id)->update([
            'status' => $approve ? 'approved' : 'rejected', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'decision_note' => filled($note) ? trim($note) : null, 'updated_at' => now(),
        ]);
        $counter->audit($approve ? 'recipe.approved' : 'recipe.rejected', ['version_id' => $row->id, 'recipe_id' => $row->recipe_id, 'note' => $note]);
    }

    // ------------------------------------------------------------------ exact expansion and costing

    /**
     * Ingredients needed for one whole batch of a version, as exact fractions of thousandths of each ingredient's base unit.
     *
     * @return array<int,array{0:int,1:int}> ingredient id => fraction
     */
    public static function batch(int $restaurant, int $branch, object $version, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw ValidationException::withMessages(['recipe' => 'Prep items are nested too deeply.']);
        }
        $out = [];
        $waste = [10000 + (int) $version->waste_bp, 10000];
        foreach (DB::table('recipe_lines')->where('restaurant_id', $restaurant)->where('version_id', $version->id)->get() as $line) {
            $scaled = Units::mul([(int) $line->quantity_milli, 1], $waste);
            if ($line->ingredient_id !== null) {
                $out[$line->ingredient_id] = isset($out[$line->ingredient_id]) ? Units::add($out[$line->ingredient_id], $scaled) : $scaled;

                continue;
            }
            $sub = self::active($restaurant, $branch, (int) $line->sub_recipe_id)
                ?? throw ValidationException::withMessages(['recipe' => 'A prep item used in this recipe has no approved version.']);
            $share = Units::mul($scaled, [1, (int) $sub->yield_milli]);
            foreach (self::batch($restaurant, $branch, $sub, $depth + 1) as $ingredient => $amount) {
                $part = Units::mul($amount, $share);
                $out[$ingredient] = isset($out[$ingredient]) ? Units::add($out[$ingredient], $part) : $part;
            }
        }

        return $out;
    }

    /** Ingredients for one portion of a dish version (for a prep version: per one unit of its yield measure, i.e. per 1.000 of the output). */
    public static function perPortion(int $restaurant, int $branch, object $version): array
    {
        $out = [];
        foreach (self::batch($restaurant, $branch, $version) as $ingredient => $amount) {
            $out[$ingredient] = Units::mul($amount, [1000, (int) $version->yield_milli]);   // per 1.000 portion
        }

        return $out;
    }

    /** Estimated cost of one portion (dish) or of the whole batch (prep), at current standard ingredient costs. */
    public static function cost(Counter $counter, object $version): int
    {
        $restaurant = $counter->staff->restaurant_id;
        $recipe = DB::table('recipes')->where('restaurant_id', $restaurant)->where('id', $version->recipe_id)->first();
        $amounts = $recipe->kind === 'dish' ? self::perPortion($restaurant, $counter->branch->id, $version) : self::batch($restaurant, $counter->branch->id, $version);
        $ingredients = DB::table('ingredients')->where('restaurant_id', $restaurant)->whereIn('id', array_keys($amounts))->get()->keyBy('id');
        $total = [0, 1];
        foreach ($amounts as $id => $fraction) {
            $ingredient = $ingredients[$id];
            $total = Units::add($total, Units::mul($fraction, [(int) $ingredient->cost_minor, Units::divisor($ingredient->base_unit)]));
        }

        return Units::round($total);
    }
}
