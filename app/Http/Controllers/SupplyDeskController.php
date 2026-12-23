<?php

namespace App\Http\Controllers;

use App\Domain\Pos\Counter;
use App\Domain\Procurement\ChefDemand;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Chef ordering (the store) and the Supply Chain Manager's desk. */
class SupplyDeskController
{
    private function counter(Request $request, string $branch, string $permission): Counter
    {
        $counter = Counter::procurement($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    public function store(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'procurement.order');
        $query = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:60'], 'category' => ['nullable', 'string', 'max:30']]);
        $day = ChefDemand::neededOn($counter, $query['date'] ?? null);

        return view('procurement.store', [
            'counter' => $counter, 'day' => $day, 'today' => ChefDemand::today($counter), 'q' => $query['q'] ?? '', 'category' => $query['category'] ?? '',
            'shelf' => ChefDemand::shelf($counter, $day->toDateString(), $query['q'] ?? null, $query['category'] ?? null),
            'categories' => ChefDemand::categories($counter), 'lines' => ChefDemand::lines($counter, $day->toDateString()),
        ]);
    }

    public function saveStore(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.order');
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'ingredient_id' => ['required', 'integer', 'min:1'], 'quantity' => ['nullable', 'string', 'max:14'], 'remarks' => ['nullable', 'string', 'max:160'],
            'q' => ['nullable', 'string', 'max:60'], 'category' => ['nullable', 'string', 'max:30']]);
        $counter->locked(fn (Counter $locked) => ChefDemand::save($locked, $input));

        return to_route('staff.procurement.store', [$branch, 'date' => $input['date'], 'q' => $input['q'] ?? null, 'category' => $input['category'] ?? null])->with('status', 'Saved. The Supply Chain Manager is told.');
    }

    public function desk(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $query = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'tab' => ['nullable', 'in:today,demand,orders']]);
        $day = ChefDemand::neededOn($counter, $query['date'] ?? null);
        $tab = $query['tab'] ?? 'today';
        if ($tab === 'demand') {
            $counter->locked(fn (Counter $locked) => ChefDemand::seen($locked, $day->toDateString()));
        }

        return view('procurement.desk', [
            'counter' => $counter, 'day' => $day, 'tab' => $tab, 'notices' => ChefDemand::notices($counter),
            'rows' => $tab === 'demand' ? ChefDemand::desk($counter, $day->toDateString()) : [],
            'drafts' => $counter->rows('purchase_orders')->where('status', 'draft')->orderBy('expected_on')->orderBy('id')->get(),
            'draftLines' => $tab === 'orders' ? DB::table('purchase_order_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
                ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.branch_id', $counter->branch->id)
                ->whereIn('l.purchase_order_id', $counter->rows('purchase_orders')->where('status', 'draft')->select('id'))->orderBy('i.name')->get(['l.*', 'i.name as ingredient', 'i.base_unit'])->groupBy('purchase_order_id') : collect(),
            'suppliers' => DB::table('suppliers')->where('restaurant_id', $counter->staff->restaurant_id)->where('is_active', true)->orderBy('name')->get(),
            'listing' => DB::table('supplier_items')->where('restaurant_id', $counter->staff->restaurant_id)->get(['supplier_id', 'ingredient_id'])->groupBy('ingredient_id')->map(fn ($rows) => $rows->pluck('supplier_id')->all()),
        ]);
    }

    public function acknowledge(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $counter->locked(fn (Counter $locked) => ChefDemand::acknowledge($locked));

        return to_route('staff.procurement.desk', [$branch])->with('status', 'Marked as read.');
    }

    public function makeOrders(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'source' => ['required', 'in:chef,forecast,both'], 'ingredients' => ['required', 'array', 'max:300'], 'ingredients.*' => ['integer', 'min:1']]);
        $made = $counter->locked(fn (Counter $locked) => ChefDemand::makeOrders($locked, $input['date'], $input['source'], $input['ingredients']));

        return to_route('staff.procurement.desk', [$branch, 'tab' => 'orders', 'date' => $input['date']])->with('status', count($made).' draft order(s) ready. Check the supplier, then place them.');
    }

    public function changeSupplier(Request $request, string $branch, string $order, string $line): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $input = $request->validate(['supplier_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:250']]);
        abort_unless($counter->rows('purchase_order_lines')->where('id', $line)->where('purchase_order_id', $order)->exists(), 404);
        $counter->locked(fn (Counter $locked) => ChefDemand::changeSupplier($locked, (int) $line, (int) $input['supplier_id'], $input['reason']));

        return to_route('staff.procurement.desk', [$branch, 'tab' => 'orders'])->with('status', 'Supplier changed.');
    }
}
