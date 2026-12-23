<?php

namespace App\Http\Controllers;

use App\Domain\Inventory\Stock;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Procurement\Demand;
use App\Domain\Procurement\Forecast;
use App\Domain\Procurement\Purchasing;
use App\Domain\Procurement\SupplierPlan;
use App\Domain\Procurement\Suppliers;
use App\Domain\Procurement\Transfers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProcurementController
{
    private function counter(Request $request, string $branch, string $permission = 'procurement.view'): Counter
    {
        $counter = Counter::procurement($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    private function go(string $route, string $branch, string $message, array $params = []): RedirectResponse
    {
        return to_route('staff.procurement.'.$route, [$branch, ...$params])->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('procurement.index', ['counter' => $counter, 'rows' => Forecast::run($counter), 'labels' => Forecast::STATUS]);
    }

    // ------------------------------------------------------------------ suppliers

    public function suppliers(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('procurement.suppliers', ['counter' => $counter, 'suppliers' => Suppliers::all($counter)]);
    }

    public function saveSupplier(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.suppliers');
        $input = $request->validate(['id' => ['nullable', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:25'], 'notes' => ['nullable', 'string', 'max:250']]);
        $input['is_active'] = $request->boolean('is_active', ! isset($input['id']));
        $id = $counter->locked(fn (Counter $locked) => Suppliers::save($locked, $input['id'] ?? null, $input));

        return $this->go('supplier', $branch, 'Supplier saved.', [$id]);
    }

    public function supplier(Request $request, string $branch, string $supplier): View
    {
        $counter = $this->counter($request, $branch);
        $row = Suppliers::find($counter, $supplier);

        return view('procurement.supplier', ['counter' => $counter, 'supplier' => $row, 'items' => Suppliers::items($counter, $row->id), 'ingredients' => Stock::ingredients($counter, true), 'units' => Units::UNITS]);
    }

    public function saveItem(Request $request, string $branch, string $supplier): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.suppliers');
        $input = $request->validate([
            'ingredient_id' => ['required', 'integer', 'min:1'], 'lead_days' => ['required', 'integer', 'min:0', 'max:60'], 'pack' => ['required', 'string', 'max:14'], 'pack_unit' => ['required', Rule::in(array_keys(Units::UNITS))],
            'min_packs' => ['required', 'integer', 'min:1', 'max:10000'], 'price' => ['nullable', 'string', Money::INPUT], 'preferred' => ['sometimes', 'boolean'],
        ]);
        $input['preferred'] = $request->boolean('preferred');
        $sooner = $counter->locked(fn (Counter $locked) => Suppliers::saveItem($locked, (int) $supplier, $input));

        return $this->go('supplier', $branch, $sooner > 0 ? "Saved. {$sooner} ingredient(s) now need ordering sooner at this branch." : 'Saved. Reorder warnings were recomputed.', [$supplier]);
    }

    // ------------------------------------------------------------------ supplier by day of the month

    public function plan(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $ingredients = Stock::ingredients($counter, true);
        $chosen = $ingredients->firstWhere('id', (int) $request->query('ingredient')) ?? $ingredients->first();
        $rules = $chosen ? SupplierPlan::rules($counter, (int) $chosen->id) : collect();
        $suppliers = $chosen ? SupplierPlan::suppliersOf($counter, (int) $chosen->id) : collect();
        $preferred = $chosen ? Suppliers::preferred($counter)->get($chosen->id) : null;
        // what the month looks like: day => supplier name (a branch rule beats a restaurant rule, then the preferred supplier)
        $days = [];
        for ($day = 1; $day <= 31; $day++) {
            $match = $rules->filter(fn ($r) => $r->day_from <= $day && $r->day_to >= $day)->sortBy(fn ($r) => $r->branch_id === null ? 1 : 0)->first();
            $days[$day] = $match?->supplier ?? $preferred?->supplier;
        }

        return view('procurement.plan', ['counter' => $counter, 'ingredients' => $ingredients, 'chosen' => $chosen, 'rules' => $rules, 'suppliers' => $suppliers, 'days' => $days, 'preferred' => $preferred]);
    }

    public function saveRange(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.suppliers');
        $input = $request->validate(['ingredient_id' => ['required', 'integer', 'min:1'], 'supplier_id' => ['required', 'integer', 'min:1'], 'day_from' => ['required', 'integer', 'min:1', 'max:31'],
            'day_to' => ['required', 'integer', 'min:1', 'max:31'], 'scope' => ['required', Rule::in(['branch', 'restaurant'])]]);
        $counter->locked(fn (Counter $locked) => SupplierPlan::save($locked, $input));

        return to_route('staff.procurement.plan', [$branch, 'ingredient' => $input['ingredient_id']])->with('status', 'Days saved.');
    }

    public function removeRange(Request $request, string $branch, string $range): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.suppliers');
        $ingredient = (int) DB::table('supplier_ranges')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $range)->value('ingredient_id');
        $counter->locked(fn (Counter $locked) => SupplierPlan::remove($locked, (int) $range));

        return to_route('staff.procurement.plan', [$branch, 'ingredient' => $ingredient])->with('status', 'Rule removed.');
    }

    public function safety(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.suppliers');
        $input = $request->validate(['ingredient_id' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'string', 'max:14'], 'unit' => ['required', Rule::in(array_keys(Units::UNITS))]]);
        $counter->locked(fn (Counter $locked) => Suppliers::saveSafety($locked, (int) $input['ingredient_id'], $input['quantity'], $input['unit']));

        return $this->go('index', $branch, 'Safety buffer saved.');
    }

    // ------------------------------------------------------------------ requisitions

    public function requisitions(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('procurement.requisitions', ['counter' => $counter, 'list' => $counter->rows('requisitions')->orderByDesc('id')->limit(100)->get()]);
    }

    public function storeRequisition(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $input = $request->validate(['note' => ['nullable', 'string', 'max:250']]);
        $id = $counter->locked(fn (Counter $locked) => Purchasing::create($locked, $request->boolean('from_warnings'), $input['note'] ?? null));

        return $this->go('requisition', $branch, 'Requisition started.', [$id]);
    }

    public function requisition(Request $request, string $branch, string $requisition): View
    {
        $counter = $this->counter($request, $branch);
        $row = Purchasing::requisition($counter, $requisition);

        return view('procurement.requisition', [
            'counter' => $counter, 'requisition' => $row, 'lines' => Purchasing::lines($counter, $row->id), 'ingredients' => Stock::ingredients($counter, true), 'suppliers' => Suppliers::all($counter)->where('is_active', true),
            'units' => Units::UNITS, 'orders' => $counter->rows('purchase_orders')->where('requisition_id', $row->id)->get(),
        ]);
    }

    public function addLine(Request $request, string $branch, string $requisition): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $input = $request->validate(['ingredient_id' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'string', 'max:14'], 'unit' => ['required', Rule::in(array_keys(Units::UNITS))], 'supplier_id' => ['nullable', 'integer', 'min:1']]);
        $counter->locked(fn (Counter $locked) => Purchasing::addLine($locked, (int) $requisition, $input));

        return $this->go('requisition', $branch, 'Line added.', [$requisition]);
    }

    public function removeLine(Request $request, string $branch, string $requisition, string $line): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.request');
        $counter->locked(fn (Counter $locked) => Purchasing::removeLine($locked, (int) $requisition, (int) $line));

        return $this->go('requisition', $branch, 'Line removed.', [$requisition]);
    }

    public function step(Request $request, string $branch, string $requisition, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch, $action === 'submit' ? 'procurement.request' : 'procurement.approve');
        $input = $request->validate(['note' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => $action === 'submit' ? Purchasing::submit($locked, (int) $requisition) : Purchasing::decide($locked, (int) $requisition, $action === 'approve', $input['note'] ?? null));

        return $this->go('requisition', $branch, ['submit' => 'Sent for approval.', 'approve' => 'Approved. Purchase order drafts were created.', 'reject' => 'Rejected.'][$action], [$requisition]);
    }

    // ------------------------------------------------------------------ purchase orders

    public function orders(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $list = DB::table('purchase_orders as o')->join('suppliers as s', fn ($j) => $j->on('s.restaurant_id', '=', 'o.restaurant_id')->on('s.id', '=', 'o.supplier_id'))
            ->where('o.restaurant_id', $counter->staff->restaurant_id)->where('o.branch_id', $counter->branch->id)->orderByDesc('o.id')->limit(100)->get(['o.*', 's.name as supplier']);

        return view('procurement.orders', ['counter' => $counter, 'list' => $list]);
    }

    public function order(Request $request, string $branch, string $order): View
    {
        $counter = $this->counter($request, $branch);
        $po = Purchasing::order($counter, $order);

        return view('procurement.order', [
            'counter' => $counter, 'order' => $po, 'supplier' => Suppliers::find($counter, $po->supplier_id), 'lines' => Purchasing::orderLines($counter, $po->id),
            'receipts' => Purchasing::receipts($counter, $po->id), 'units' => Units::UNITS, 'methods' => Counter::METHODS,
        ]);
    }

    public function orderStep(Request $request, string $branch, string $order, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.view');
        abort_unless($counter->can('procurement.place') || $counter->can('procurement.approve'), 403);
        $input = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => $action === 'place' ? Purchasing::place($locked, (int) $order) : Purchasing::cancel($locked, (int) $order, $input['reason'] ?? null));

        return $this->go('order', $branch, $action === 'place' ? 'Order placed.' : 'Order cancelled.', [$order]);
    }

    public function receive(Request $request, string $branch, string $order): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.receive');
        $input = $request->validate(['key' => ['required', 'uuid'], 'invoice' => ['nullable', 'string', 'max:120'], 'lines' => ['required', 'array', 'max:100'], 'lines.*.quantity' => ['nullable', 'string', 'max:14'], 'lines.*.unit' => ['nullable', Rule::in(array_keys(Units::UNITS))]]);
        $counter->locked(fn (Counter $locked) => Purchasing::receive($locked, (int) $order, $input['lines'], $input['invoice'] ?? null, $input['key']));

        return $this->go('order', $branch, 'Goods received. Stock and the payable were recorded.', [$order]);
    }

    public function pay(Request $request, string $branch, string $order, string $receipt): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.pay');
        $input = $request->validate(['key' => ['required', 'uuid'], 'amount' => ['required', 'string', Money::INPUT], 'method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'reference' => ['nullable', 'string', 'max:120']]);
        $counter->locked(fn (Counter $locked) => Purchasing::pay($locked, (int) $receipt, $input));

        return $this->go('order', $branch, 'Payment recorded.', [$order]);
    }

    // ------------------------------------------------------------------ transfers and demand notes

    public function transfers(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('procurement.transfers', ['counter' => $counter, 'list' => Transfers::mine($counter), 'destinations' => Transfers::destinations($counter), 'ingredients' => Stock::ingredients($counter, true), 'units' => Units::UNITS]);
    }

    public function sendTransfer(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.transfer');
        $input = $request->validate(['to' => ['required', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:250'], 'lines' => ['required', 'array', 'max:50'], 'lines.*.ingredient_id' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['nullable', 'string', 'max:14'], 'lines.*.unit' => ['required', Rule::in(array_keys(Units::UNITS))]]);
        $id = $counter->locked(fn (Counter $locked) => Transfers::send($locked, (int) $input['to'], $input['lines'], $input['note'] ?? null));

        return $this->go('transfer', $branch, 'Transfer sent. The other branch must confirm what arrived.', [$id]);
    }

    public function transfer(Request $request, string $branch, string $transfer): View
    {
        $counter = $this->counter($request, $branch);
        $row = Transfers::find($counter, $transfer);

        return view('procurement.transfer', ['counter' => $counter, 'transfer' => $row, 'lines' => Transfers::lines($counter, $row->id), 'branches' => DB::table('branches')->where('restaurant_id', $row->restaurant_id)->pluck('name', 'id'), 'units' => Units::UNITS]);
    }

    public function transferStep(Request $request, string $branch, string $transfer, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.transfer');
        $input = $request->validate(['reason' => ['nullable', 'string', 'max:250'], 'counted' => ['sometimes', 'array', 'max:50'], 'counted.*.quantity' => ['nullable', 'string', 'max:14'], 'counted.*.unit' => ['nullable', Rule::in(array_keys(Units::UNITS))]]);
        $counter->locked(fn (Counter $locked) => $action === 'receive' ? Transfers::receive($locked, (int) $transfer, $input['counted'] ?? []) : Transfers::cancel($locked, (int) $transfer, $input['reason'] ?? null));

        return $this->go('transfer', $branch, $action === 'receive' ? 'Transfer received.' : 'Transfer cancelled and stock returned.', [$transfer]);
    }

    public function demand(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('procurement.demand', ['counter' => $counter, 'list' => Demand::list($counter), 'kinds' => Demand::KINDS]);
    }

    public function addDemand(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.demand');
        $input = $request->validate(['kind' => ['required', Rule::in(array_keys(Demand::KINDS))], 'label' => ['required', 'string', 'max:80'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d'], 'change' => ['required', 'numeric', 'min:-90', 'max:200']]);
        $counter->locked(fn (Counter $locked) => Demand::add($locked, $input));

        return $this->go('demand', $branch, 'Demand note saved. The forecast now uses it.');
    }

    public function toggleDemand(Request $request, string $branch, string $event): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'procurement.demand');
        $counter->locked(fn (Counter $locked) => Demand::toggle($locked, (int) $event));

        return $this->go('demand', $branch, 'Demand note updated.');
    }
}
