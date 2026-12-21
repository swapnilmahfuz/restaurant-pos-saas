<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Tables\Floor;
use App\Domain\Tables\Plan;
use App\Domain\Tables\Qr;
use App\Domain\Tables\QrCardImage;
use App\Models\Staff;
use App\Support\Images;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TablesController
{
    private function counter(Request $request, string $branch): Counter
    {
        return Counter::tables($request->user('staff'), $branch);
    }

    private function back(string $branch, string $message): RedirectResponse
    {
        return redirect()->route('staff.tables.index', $branch)->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        Plan::prepare($counter);
        $tables = $counter->rows('dining_tables')->orderBy('section')->orderBy('code')->get();
        $visits = $counter->rows('table_visits')->where('status', 'open')->get()->keyBy('table_id');
        $waiters = Staff::query()->where('restaurant_id', $counter->staff->restaurant_id)->where('role', 'waiter')->where('is_active', true)
            ->whereHas('branches', fn ($query) => $query->whereKey($counter->branch->id))->orderBy('name')->get(['id', 'name']);
        $bills = $counter->rows('pos_bills')->whereIn('table_visit_id', $visits->pluck('id'))->pluck('id', 'table_visit_id');

        return view('tables.index', [
            'counter' => $counter, 'tables' => $tables, 'visits' => $visits, 'bills' => $bills, 'waiters' => $waiters->keyBy('id'),
            'capture' => Customers::canCapture($counter), 'types' => Floor::TYPES, 'pending' => Floor::pendingCount($counter),
        ] + $this->planData($request, $counter, $tables, $visits));
    }

    /** The floor plan of the chosen area: its tables (with live state), walls, doors and counters. */
    private function planData(Request $request, Counter $counter, $tables, $visits): array
    {
        $floors = Plan::floors($counter);
        $areas = $floors->flatMap->areas;
        $area = $areas->firstWhere('id', (int) $request->query('area')) ?? $areas->first();
        $waiting = $counter->rows('guest_requests')->where('status', 'pending')->pluck('table_id')->flip();
        $placed = $area ? $tables->where('area_id', $area->id)->whereNotNull('plan_x')->values() : collect();

        return [
            'floors' => $floors, 'area' => $area, 'floor' => $area ? $floors->firstWhere('id', $area->floor_id) : null,
            'planTables' => $placed, 'waiting' => $waiting, 'unplaced' => $tables->whereNull('plan_x')->values(),
            'planItems' => $area ? $counter->rows('plan_items')->where('area_id', $area->id)->orderBy('id')->get() : collect(),
            'editing' => $counter->can('tables.manage') && $request->boolean('edit'),
            'cols' => Plan::COLUMNS, 'rows' => Plan::ROWS,
        ];
    }

    private function planBack(Request $request, string $branch, ?int $area, string $message): RedirectResponse
    {
        $query = array_filter(['area' => $area, 'edit' => $request->boolean('edit') ? 1 : null]);

        return redirect()->route('staff.tables.index', ['branch' => $branch] + $query)->with('status', $message);
    }

    public function addFloor(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        $floor = $counter->locked(fn (Counter $locked) => Plan::addFloor($locked, $name));
        $area = $counter->rows('floor_areas')->where('floor_id', $floor)->value('id');

        return $this->planBack($request->merge(['edit' => 1]), $branch, $area, 'Floor added.');
    }

    public function addArea(Request $request, string $branch, string $floor): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        $area = $counter->locked(fn (Counter $locked) => Plan::addArea($locked, (int) $floor, $name));

        return $this->planBack($request->merge(['edit' => 1]), $branch, $area, 'Area added.');
    }

    public function removeFloor(Request $request, string $branch, string $floor): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Plan::removeFloor($locked, (int) $floor));

        return $this->planBack($request->merge(['edit' => 1]), $branch, null, 'Floor removed.');
    }

    public function removeArea(Request $request, string $branch, string $area): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Plan::removeArea($locked, (int) $area));

        return $this->planBack($request->merge(['edit' => 1]), $branch, null, 'Area removed.');
    }

    public function layout(Request $request, string $branch, string $area): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.manage'), 403);
        $data = json_decode((string) $request->input('layout'), true);
        abort_unless(is_array($data), 422, 'The layout could not be read.');
        $block = ['x' => ['required', 'integer', 'min:0', 'max:40'], 'y' => ['required', 'integer', 'min:0', 'max:40'], 'w' => ['required', 'integer', 'min:1', 'max:40'], 'h' => ['required', 'integer', 'min:1', 'max:40']];
        $valid = validator($data, [
            'tables' => ['present', 'array', 'max:300'], 'tables.*.id' => ['required', 'integer', 'min:1'],
            'items' => ['present', 'array', 'max:300'], 'items.*.kind' => ['required', Rule::in(Plan::KINDS)], 'items.*.label' => ['nullable', 'string', 'max:40'],
            'tables.*.seats' => ['nullable', 'array:top,right,bottom,left'], 'tables.*.seats.*' => ['required', 'integer', 'min:0', 'max:50'],
        ] + collect($block)->mapWithKeys(fn ($rule, $key) => ['tables.*.'.$key => $rule, 'items.*.'.$key => $rule])->all())->validate();
        $counter->locked(fn (Counter $locked) => Plan::saveLayout($locked, (int) $area, $valid['tables'], $valid['items']));

        return $this->planBack($request->merge(['edit' => 1]), $branch, (int) $area, 'Layout saved.');
    }

    public function save(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'code' => ['required', 'string', 'max:20', 'regex:/\A[\pL\pN][\pL\pN \-_.#]*\z/u'],
            'type' => ['nullable', Rule::in(array_keys(Floor::TYPES))],
            'capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'section' => ['nullable', 'string', 'max:40'],
            'shape' => ['nullable', Rule::in(['square', 'round'])],
            'area_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $input['code'] = trim($input['code']);
        $counter->locked(fn (Counter $locked) => Floor::save($locked, $input['id'] ?? null, $input));

        return $this->back($branch, 'Table saved.');
    }

    public function status(Request $request, string $branch, string $table): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $counter->locked(fn (Counter $locked) => Floor::setActive($locked, (int) $table, (bool) $active));

        return $this->back($branch, $active ? 'Table activated.' : 'Table deactivated.');
    }

    public function guestOrdering(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $counter->locked(fn (Counter $locked) => Floor::setGuestOrdering($locked, (bool) $enabled));

        return $this->back($branch, $enabled ? 'Guest QR ordering is on.' : 'Guest QR ordering is off.');
    }

    public function qr(Request $request, string $branch, string $table): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $action = $request->validate(['action' => ['required', Rule::in(['regenerate', 'revoke'])]])['action'];
        $counter->locked(fn (Counter $locked) => $action === 'revoke' ? Floor::revokeQr($locked, (int) $table) : Floor::regenerateQr($locked, (int) $table));

        return $this->back($branch, $action === 'revoke' ? 'QR code revoked. The printed code no longer works.' : 'New QR code created. Print it and discard the old one.');
    }

    public function png(Request $request, string $branch, string $table): Response
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.manage'), 403);
        $row = Floor::table($counter, $table);
        abort_if($row->public_token === null || ! $row->is_active, 404);

        $url = Floor::guestUrl($row->public_token);
        $image = QrCardImage::available()
            ? QrCardImage::render($counter->staff->restaurant->name, $counter->branch->name, $row, $url, Images::file($counter->staff->restaurant->logo_path))
            : Qr::png($url);

        return response($image, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'inline; filename="table-'.$row->id.'.png"']);
    }

    public function pdf(Request $request, string $branch, ?string $table = null): Response
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.manage'), 403);
        $rows = $counter->rows('dining_tables')->where('is_active', true)->when($table, fn ($query) => $query->where('id', $table))->orderBy('section')->orderBy('code')->get();
        abort_if($table && $rows->isEmpty(), 404);
        $counter->audit('tables.qr_printed', ['table_id' => $table, 'count' => $rows->count()]);

        return response(Qr::pdf($counter->staff->restaurant->name, $counter->branch->name, $rows, Images::file($counter->staff->restaurant->logo_path), (bool) $table), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="table-qr.pdf"']);
    }

    // ---- visits and waiters

    public function openVisit(Request $request, string $branch, string $table): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $guests = $request->validate(['guests' => ['nullable', 'integer', 'min:1', 'max:200']])['guests'] ?? null;
        $counter->locked(fn (Counter $locked) => Floor::openVisit($locked, (int) $table, $guests));

        return $this->back($branch, 'Table opened.');
    }

    public function closeVisit(Request $request, string $branch, string $visit): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Floor::closeVisit($locked, (int) $visit));

        return $this->back($branch, 'Table closed.');
    }

    public function assign(Request $request, string $branch, string $visit): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $waiter = $request->validate(['waiter_id' => ['nullable', 'integer', 'min:1']])['waiter_id'] ?? null;
        $counter->locked(fn (Counter $locked) => Floor::assignWaiter($locked, (int) $visit, $waiter));

        return $this->back($branch, 'Waiter updated.');
    }

    public function customer(Request $request, string $branch, string $visit): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['sometimes', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Customers::attachToVisit($locked, (int) $visit, $input));

        return $this->back($branch, 'Customer saved on this table.');
    }

    public function claim(Request $request, string $branch, string $visit): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Floor::claimVisit($locked, (int) $visit));

        return $this->back($branch, 'You are now serving this table.');
    }

    // ---- guest requests

    public function requests(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.requests'), 403);
        $list = $counter->rows('guest_requests')->orderByRaw("status = 'pending' desc")->latest('id')->simplePaginate(30);
        $ids = collect($list->items())->pluck('id');

        return view('tables.requests', [
            'counter' => $counter, 'list' => $list,
            'tables' => $counter->rows('dining_tables')->pluck('code', 'id'),
            'lines' => $counter->rows('guest_request_lines')->whereIn('request_id', $ids)->orderBy('id')->get()->groupBy('request_id'),
        ]);
    }

    /** Live state of every table of the branch, for the plan colours: free, busy, req (guest request waiting) or off. */
    public function states(Request $request, string $branch): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $busy = $counter->rows('table_visits')->where('status', 'open')->pluck('table_id')->flip();
        $waiting = $counter->rows('guest_requests')->where('status', 'pending')->pluck('table_id')->flip();

        return response()->json(['tables' => $counter->rows('dining_tables')->get(['id', 'is_active'])->mapWithKeys(
            fn ($table) => [$table->id => ! $table->is_active ? 'off' : ($waiting->has($table->id) ? 'req' : ($busy->has($table->id) ? 'busy' : 'free'))]
        )->all()]);
    }

    public function pending(Request $request, string $branch): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.requests'), 403);

        return response()->json(['pending' => Floor::pendingCount($counter)]);
    }

    /** The popup list: pending guest requests with what the signed-in person may do with each. */
    public function alerts(Request $request, string $branch): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('tables.requests'), 403);
        $rows = $counter->rows('guest_requests')->where('status', 'pending')->orderBy('id')->limit(10)->get();
        $lines = $counter->rows('guest_request_lines')->whereIn('request_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('request_id');
        $codes = $counter->rows('dining_tables')->pluck('code', 'id');
        $payFirst = $counter->branch->pos_billing_mode === 'pay_first';
        $canAccept = $payFirst ? ($counter->can('pos.settle') && $counter->can('tables.order')) : $counter->can('tables.order');

        return response()->json(['requests' => $rows->map(function ($row) use ($lines, $codes, $payFirst, $canAccept, $branch) {
            $items = $lines[$row->id] ?? collect();

            return [
                'id' => $row->id, 'table' => (string) ($codes[$row->table_id] ?? '?'), 'note' => $row->note,
                'items' => $items->map(fn ($line) => $line->quantity.' × '.$line->product_name)->all(),
                'total' => Money::display((int) $items->sum(fn ($line) => $line->quantity * $line->unit_price_minor)),
                'pay_first' => $payFirst, 'can_accept' => $canAccept,
                'take' => route('staff.tables.take', [$branch, $row->id]), 'reject' => route('staff.tables.reject', [$branch, $row->id]),
            ];
        })->values()->all()]);
    }

    /** Accept straight from the popup: records the staff check, then Pay Later sends it on, Pay First opens the payment window. */
    public function take(Request $request, string $branch, string $guestRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Floor::verify($locked, (int) $guestRequest));
        if ($counter->branch->pos_billing_mode === 'pay_first') {
            abort_unless($counter->can('pos.settle'), 403);

            return redirect()->route('staff.pos.counter', ['branch' => $branch, 'guest_request' => (int) $guestRequest]);
        }
        $counter->locked(fn (Counter $locked) => Floor::accept($locked, (int) $guestRequest));

        return redirect()->back(fallback: route('staff.tables.requests', $branch))->with('status', 'Request accepted and sent for preparation.');
    }

    public function verify(Request $request, string $branch, string $guestRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Floor::verify($locked, (int) $guestRequest));

        return redirect()->route('staff.tables.requests', $branch)->with('status', 'Marked as checked at the table.');
    }

    public function reject(Request $request, string $branch, string $guestRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:250']])['reason'] ?? null;
        $counter->locked(fn (Counter $locked) => Floor::reject($locked, (int) $guestRequest, $reason));

        $back = $request->boolean('popup') ? redirect()->back(fallback: route('staff.tables.requests', $branch)) : redirect()->route('staff.tables.requests', $branch);

        return $back->with('status', 'Request rejected.');
    }

    public function accept(Request $request, string $branch, string $guestRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $bill = $counter->locked(fn (Counter $locked) => Floor::accept($locked, (int) $guestRequest));

        return redirect()->route('staff.tables.requests', $branch)->with('status', 'Request accepted and sent for preparation.');
    }
}
