<?php

namespace App\Http\Controllers;

use App\Domain\Inventory\Export;
use App\Domain\Inventory\Recipes;
use App\Domain\Inventory\Stock;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InventoryController
{
    private function counter(Request $request, string $branch, string $permission = 'inventory.view'): Counter
    {
        $counter = Counter::inventory($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    private function back(string $route, string $branch, string $message, array $params = []): RedirectResponse
    {
        return to_route('staff.inventory.'.$route, [$branch, ...$params])->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('inventory.index', [
            'counter' => $counter, 'ingredients' => Stock::ingredients($counter), 'onHand' => Stock::onHand($counter), 'waste' => Stock::WASTE, 'units' => Units::UNITS,
        ]);
    }

    public function ingredients(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('inventory.ingredients', ['counter' => $counter, 'ingredients' => Stock::ingredients($counter), 'bases' => Units::BASES]);
    }

    public function saveIngredient(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.ingredients');
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:80'], 'base_unit' => ['required', Rule::in(array_keys(Units::BASES))],
            'cost' => ['nullable', 'string', Money::INPUT], 'is_active' => ['sometimes', 'boolean'], 'category' => ['nullable', 'string', 'max:30'],
        ]);
        $input['is_active'] = $request->boolean('is_active', ! isset($input['id']));
        $counter->locked(fn (Counter $locked) => Stock::saveIngredient($locked, $input['id'] ?? null, $input));

        return $this->back('ingredients', $branch, 'Ingredient saved.');
    }

    private function movement(Request $request, string $branch, string $permission, array $extra): array
    {
        $counter = $this->counter($request, $branch, $permission);
        $input = $request->validate([
            'key' => ['required', 'uuid'], 'ingredient_id' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'string', 'max:14'], 'unit' => ['required', Rule::in(array_keys(Units::UNITS))],
        ] + $extra);

        return [$counter, $input];
    }

    public function receive(Request $request, string $branch): RedirectResponse
    {
        [$counter, $input] = $this->movement($request, $branch, 'inventory.receive', ['unit_cost' => ['nullable', 'string', Money::INPUT], 'reference' => ['nullable', 'string', 'max:120']]);
        $counter->locked(fn (Counter $locked) => Stock::receive($locked, $input));

        return $this->back('index', $branch, 'Stock received.');
    }

    public function waste(Request $request, string $branch): RedirectResponse
    {
        [$counter, $input] = $this->movement($request, $branch, 'inventory.adjust', ['category' => ['required', Rule::in(array_keys(Stock::WASTE))], 'note' => ['nullable', 'string', 'max:200']]);
        $counter->locked(fn (Counter $locked) => Stock::waste($locked, $input));

        return $this->back('index', $branch, 'Waste recorded.');
    }

    public function count(Request $request, string $branch): RedirectResponse
    {
        [$counter, $input] = $this->movement($request, $branch, 'inventory.adjust', ['reason' => ['required', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Stock::count($locked, $input));

        return $this->back('index', $branch, 'Count correction recorded.');
    }

    public function ledger(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $filter = $request->validate(['ingredient' => ['nullable', 'integer', 'min:1']])['ingredient'] ?? null;

        return view('inventory.ledger', [
            'counter' => $counter, 'rows' => Stock::ledger($counter, $filter)->simplePaginate(50)->withQueryString(),
            'ingredients' => Stock::ingredients($counter), 'filter' => $filter,
        ]);
    }

    // ------------------------------------------------------------------ recipes

    public function recipes(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $restaurant = $counter->staff->restaurant_id;
        $list = DB::table('recipes as r')->leftJoin('menu_products as p', fn ($j) => $j->on('p.restaurant_id', '=', 'r.restaurant_id')->on('p.id', '=', 'r.product_id'))
            ->where('r.restaurant_id', $restaurant)->orderBy('r.kind')->orderBy('r.name')->get(['r.*', 'p.name as product', 'p.price_minor']);
        $costs = [];
        foreach ($list as $recipe) {
            $version = Recipes::active($restaurant, $counter->branch->id, (int) $recipe->id);
            try {
                $costs[$recipe->id] = $version ? [$version, Recipes::cost($counter, $version)] : null;
            } catch (ValidationException) {
                $costs[$recipe->id] = [$version, null];
            }
        }

        return view('inventory.recipes', [
            'counter' => $counter, 'list' => $list, 'costs' => $costs, 'bases' => Units::BASES,
            'products' => DB::table('menu_products')->where('restaurant_id', $restaurant)->whereNull('deleted_at')->where('active', true)->whereNotIn('id', DB::table('recipes')->where('restaurant_id', $restaurant)->whereNotNull('product_id')->select('product_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeRecipe(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.recipes');
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'kind' => ['required', Rule::in(['dish', 'prep'])], 'product_id' => ['nullable', 'integer', 'min:1'],
            'yield_unit' => ['nullable', Rule::in(array_keys(Units::BASES))], 'all_branches' => ['sometimes', 'boolean'],
        ]);
        $id = $counter->locked(fn (Counter $locked) => Recipes::create($locked, $input));

        return $this->back('recipe', $branch, 'Recipe created. Add the ingredients, then submit it.', [$id]);
    }

    public function recipe(Request $request, string $branch, string $recipe): View
    {
        $counter = $this->counter($request, $branch);
        $row = Recipes::find($counter, $recipe);
        $versions = Recipes::versions($counter, $row->id)->map(function ($version) use ($counter) {
            $version->lines = Recipes::lines($counter, $version->id);
            try {
                $version->cost = Recipes::cost($counter, $version);
            } catch (ValidationException $e) {
                $version->cost = null;
                $version->cost_error = $e->validator->errors()->first();
            }

            return $version;
        });

        return view('inventory.recipe', [
            'counter' => $counter, 'recipe' => $row, 'versions' => $versions, 'statuses' => Recipes::STATUS, 'units' => Units::UNITS,
            'ingredients' => Stock::ingredients($counter, true), 'preps' => DB::table('recipes')->where('restaurant_id', $counter->staff->restaurant_id)->where('kind', 'prep')->where('is_active', true)->where('id', '!=', $row->id)->orderBy('name')->get(),
            'price' => $row->product_id ? DB::table('menu_products')->where('restaurant_id', $row->restaurant_id)->where('id', $row->product_id)->value('price_minor') : null,
            'active' => Recipes::active($counter->staff->restaurant_id, $counter->branch->id, $row->id),
        ]);
    }

    public function newVersion(Request $request, string $branch, string $recipe): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.recipes');
        $input = $request->validate(['copy' => ['nullable', 'integer', 'min:1'], 'all_branches' => ['sometimes', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Recipes::newVersion($locked, (int) $recipe, $input['copy'] ?? null, $request->boolean('all_branches')));

        return $this->back('recipe', $branch, 'New draft started.', [$recipe]);
    }

    public function saveVersion(Request $request, string $branch, string $recipe, string $version): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.recipes');
        $input = $request->validate(['yield' => ['required', 'string', 'max:14'], 'yield_unit' => ['nullable', Rule::in(array_keys(Units::UNITS))], 'waste' => ['nullable', 'string', 'max:6'], 'note' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Recipes::saveHeader($locked, (int) $version, $input));

        return $this->back('recipe', $branch, 'Draft saved.', [$recipe]);
    }

    public function addLine(Request $request, string $branch, string $recipe, string $version): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.recipes');
        $input = $request->validate([
            'source' => ['required', Rule::in(['ingredient', 'prep'])], 'ingredient_id' => ['nullable', 'integer', 'min:1'], 'sub_recipe_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['required', 'string', 'max:14'], 'unit' => ['required', Rule::in(array_keys(Units::UNITS))],
        ]);
        $counter->locked(fn (Counter $locked) => Recipes::addLine($locked, (int) $version, $input));

        return $this->back('recipe', $branch, 'Line added.', [$recipe]);
    }

    public function removeLine(Request $request, string $branch, string $recipe, string $version, string $line): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.recipes');
        $counter->locked(fn (Counter $locked) => Recipes::removeLine($locked, (int) $version, (int) $line));

        return $this->back('recipe', $branch, 'Line removed.', [$recipe]);
    }

    public function step(Request $request, string $branch, string $recipe, string $version, string $action): RedirectResponse
    {
        $permission = $action === 'submit' ? 'inventory.recipes' : 'inventory.approve';
        $counter = $this->counter($request, $branch, $permission);
        $input = $request->validate(['note' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => $action === 'submit' ? Recipes::submit($locked, (int) $version) : Recipes::decide($locked, (int) $version, $action === 'approve', $input['note'] ?? null));

        return $this->back('recipe', $branch, ['submit' => 'Sent for approval.', 'approve' => 'Version approved.', 'reject' => 'Version rejected.'][$action], [$recipe]);
    }

    public function export(Request $request, string $branch, string $type): BinaryFileResponse
    {
        $counter = $this->counter($request, $branch, 'inventory.export');
        abort_unless(in_array($type, ['stock', 'ledger', 'recipes'], true), 404);
        $path = Export::write($counter, $type);
        $counter->locked(fn (Counter $locked) => $locked->audit('inventory.exported', ['type' => $type]));

        return response()->download($path, 'inventory-'.$type.'-'.now('Asia/Dhaka')->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
