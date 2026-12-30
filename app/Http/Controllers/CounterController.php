<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Kitchen\Tickets;
use App\Domain\Pos\Billing;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Menu;
use App\Domain\Pos\Money;
use App\Domain\Pos\Tax;
use App\Domain\Pos\VoidPassword;
use App\Domain\Reports\ItemsSold;
use App\Domain\Reports\Period;
use App\Domain\Reservations\Bookings;
use App\Domain\Tables\Floor;
use App\Models\Staff;
use App\Support\Device;
use App\Support\Images;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CounterController
{
    /** Waiters, and any request that touches a table visit or guest request, run in table-service mode. */
    private function counter(Request $request, string $branch): Counter
    {
        $staff = $request->user('staff');
        $service = $staff->role === 'waiter' || $request->hasAny(['table_visit', 'guest_request', 'table_visit_id', 'guest_request_id']);

        return Counter::open($staff, $branch, $service);
    }

    /** Confirming an order (kitchen token and payment) is done by cashier, manager, staff or owner on a tablet, computer or POS terminal, never on a phone. Waiters collect orders on phones. */
    private function refusePhoneSale(Request $request, bool $page): void
    {
        if ($request->user('staff')->role !== 'waiter' && Device::isPhone($request)) {
            abort($page ? response()->view('pos.phone-locked', [], 403) : response()->json(['message' => 'Sales are taken on a tablet, computer or POS terminal, not on a phone.'], 403));
        }
    }

    public function index(Request $request, string $branch, Billing $billing): View
    {
        $this->refusePhoneSale($request, true);
        $counter = $this->counter($request, $branch);
        abort_if($counter->staff->role === 'waiter' && ! $request->has('table_visit'), 403);
        $input = $request->validate([
            'bill' => ['sometimes', 'integer', 'min:1'], 'table_visit' => ['sometimes', 'integer', 'min:1'], 'guest_request' => ['sometimes', 'integer', 'min:1'],
        ]);
        $visit = isset($input['bill']) ? $billing->bill($counter, $input['bill']) : null;
        abort_if($visit && ($visit->mode !== 'pay_later' || $visit->status !== 'open'), 409, 'Only open Pay Later visits accept additional orders.');

        $tableVisit = null;
        $prefill = null;
        $table = null;
        if (isset($input['table_visit'])) {
            abort_unless($counter->can('tables.order') && $counter->branch->pos_billing_mode === 'pay_later', 403);
            $tableVisit = Floor::visit($counter, $input['table_visit']);
            abort_unless($tableVisit->status === 'open', 409, 'This table visit is closed.');
            abort_if($counter->staff->role === 'waiter' && (int) $tableVisit->waiter_id !== $counter->staff->id, 403, 'This table is not assigned to you.');
            $table = Floor::table($counter, $tableVisit->table_id);
        }
        if (isset($input['guest_request'])) {
            abort_unless($counter->can('tables.requests') && $counter->can('tables.order') && $counter->branch->pos_billing_mode === 'pay_first' && $counter->can('pos.settle'), 403);
            $guest = $counter->rows('guest_requests')->where('id', $input['guest_request'])->firstOrFail();
            abort_unless($guest->status === 'pending' && $guest->verified_by !== null, 409, 'This request is not waiting for payment.');
            $table = Floor::table($counter, $guest->table_id);
            $names = Menu::available($counter)->pluck('p.name', 'p.id');
            $prefill = array_map(fn ($line) => ['product_id' => $line['product_id'], 'name' => $names[$line['product_id']], 'unit_price_minor' => $line['unit_price_minor'], 'quantity' => $line['quantity'], 'note' => $line['note'] ?? ''], Floor::currentLines($counter, $guest->id));
        }

        $tables = ! $visit && ! $tableVisit && ! isset($guest) && $counter->staff->role !== 'waiter' && Floor::hasModule($counter)
            ? $counter->rows('dining_tables')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'capacity'])->all() : [];
        $busy = $tables ? ($counter->branch->pos_billing_mode === 'pay_later' ? $counter->rows('table_visits')->where('status', 'open')->pluck('table_id')->all() : []) : [];

        // Waiters of this branch for the order window; and the reservation advance held for a table (information only: it is applied when the bill is settled).
        $waiters = $counter->staff->role === 'waiter' ? [] : Staff::query()->where('restaurant_id', $counter->staff->restaurant_id)->where('role', 'waiter')->where('is_active', true)
            ->whereHas('branches', fn ($branches) => $branches->whereKey($counter->branch->id)->where('branches.is_active', true)->where('branches.approval_status', 'approved'))
            ->orderBy('name')->get(['id', 'name'])->all();
        $advances = DB::table('table_visits as v')->join('reservations as r', fn ($join) => $join->on('r.restaurant_id', '=', 'v.restaurant_id')->on('r.table_visit_id', '=', 'v.id'))
            ->join('reservation_advances as a', 'a.reservation_id', '=', 'r.id')->where('v.restaurant_id', $counter->staff->restaurant_id)->where('v.branch_id', $counter->branch->id)->where('v.status', 'open')
            ->selectRaw('v.table_id, v.id as visit_id, a.amount_minor - a.applied_minor - a.refunded_minor - a.forfeited_minor as held')->get()->filter(fn ($row) => (int) $row->held > 0);
        $contextTable = $table?->id ?? ($visit?->table_visit_id ? $counter->rows('table_visits')->where('id', $visit->table_visit_id)->value('table_id') : null);

        $inUse = Tickets::tokensInUse($counter);

        return view('pos.counter', [
            'tokensInUse' => $inUse, 'freeToken' => Tickets::freeToken($inUse), 'overdue' => in_array($counter->staff->role, ['owner', 'manager', 'cashier', 'chef'], true) ? Tickets::overdue($counter) : 0, 'waiters' => $waiters, 'advanceByTable' => $advances->pluck('held', 'table_id')->map(fn ($held) => (int) $held)->all(), 'contextTable' => $contextTable,
            'tables' => $tables, 'busyTables' => $busy, 'counter' => $counter, 'visit' => $visit, 'methods' => Counter::METHODS,
            'capture' => Customers::canCapture($counter), 'tableVisit' => $tableVisit, 'guestRequest' => $guest ?? null, 'prefill' => $prefill, 'table' => $table,
        ]);
    }

    public function menu(Request $request, string $branch): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'category' => ['nullable', 'integer', 'min:1']]);
        $menu = Menu::available($counter);
        $categories = (clone $menu)->reorder()->select('c.id', 'c.name')->distinct()->orderBy('c.name')->get();
        if (isset($input['q'])) {
            $literal = strtr($input['q'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $menu->whereRaw("p.name LIKE ? ESCAPE '!'", ['%'.$literal.'%']);
        }
        $menu->when($input['category'] ?? null, fn ($query, $category) => $query->where('p.category_id', $category));
        $products = $menu->orderBy('p.name')->orderBy('p.id')->simplePaginate(60);

        $pictures = DB::table('menu_products')->where('restaurant_id', $counter->staff->restaurant_id)->whereNotNull('photo_path')
            ->whereIn('id', array_map(fn ($product) => $product->id, $products->items()))->pluck('id')->flip();
        $items = array_map(fn ($product) => (array) $product + ['photo' => isset($pictures[$product->id]) ? route('staff.pos.photo', [$branch, $product->id]) : null], $products->items());

        return response()->json(['categories' => $categories, 'products' => $items, 'more' => $products->hasMorePages()]);
    }

    public function photo(Request $request, string $branch, string $product)
    {
        $counter = $this->counter($request, $branch);

        return Images::response(DB::table('menu_products')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $product)->value('photo_path'));
    }

    /** Orders the kitchen marked ready and nobody has served yet (waiters see only their own tables). */
    public function ready(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch, $request->user('staff')->role === 'waiter');
        abort_unless($counter->can('orders.deliver'), 403);

        $token = trim((string) $request->query('token', ''));

        return view('pos.ready', ['counter' => $counter, 'tickets' => Tickets::toServe($counter), 'token' => $token, 'found' => $token !== '' ? Tickets::byToken($counter, mb_substr($token, 0, 40)) : null]);
    }

    public function serve(Request $request, string $branch, string $order): RedirectResponse
    {
        $counter = Counter::open($request->user('staff'), $branch, $request->user('staff')->role === 'waiter');
        $input = $request->validate(['line' => ['nullable', 'integer', 'min:1'], 'back' => ['nullable', 'in:kitchen']]);
        $counter->locked(fn (Counter $locked) => Tickets::serve($locked, (int) $order, $input['line'] ?? null));

        return to_route(($input['back'] ?? null) === 'kitchen' ? 'staff.kitchen.index' : 'staff.pos.ready', $branch);
    }

    public function customer(Request $request, string $branch, string $bill): RedirectResponse
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $input = $request->validate(['customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['sometimes', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Customers::attachToBill($locked, (int) $bill, $input));

        return to_route('staff.pos.bill', [$branch, $bill])->with('status', 'Customer saved on this bill.');
    }

    /** Items sold: what was sold in a period and the orders each item was in. Same people as Order History. */
    public function itemsSold(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $input = $request->validate([
            'range' => ['nullable', Rule::in(['today', 'yesterday', 'week', 'last_week', 'month', 'custom'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'category' => ['nullable', 'string', 'max:80'], 'q' => ['nullable', 'string', 'max:60'],
            'sort' => ['nullable', Rule::in(['quantity', 'amount', 'name', 'category', 'comp'])], 'dir' => ['nullable', Rule::in(['asc', 'desc'])], 'item' => ['nullable', 'string', 'max:120'],
        ]);
        $cutoff = $counter->branch->business_day_cutoff ?? '00:00';
        $range = $input['range'] ?? 'today';
        $custom = $range === 'custom' && filled($input['from'] ?? null) && filled($input['to'] ?? null);
        [$from, $to, $label] = Period::resolve($custom ? null : ($range === 'custom' ? 'today' : $range), $custom ? $input['from'] : null, $custom ? $input['to'] : null, $cutoff);
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= ItemsSold::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'The longest range is 3 months. Choose a shorter one.']);
        }
        $sort = $input['sort'] ?? 'quantity';
        $descending = ($input['dir'] ?? ($sort === 'name' || $sort === 'category' ? 'asc' : 'desc')) === 'desc';
        $report = ItemsSold::report($counter, $from, $to, $input['category'] ?? null, $input['q'] ?? null, $sort, $descending);

        return view('pos.items-sold', [
            'counter' => $counter, 'range' => $custom ? 'custom' : ($range === 'custom' ? 'today' : $range), 'from' => $from, 'to' => $to, 'label' => $label, 'category' => $input['category'] ?? '', 'q' => $input['q'] ?? '',
            'sort' => $sort, 'descending' => $descending, 'report' => $report, 'open' => $input['item'] ?? null,
            'orders' => filled($input['item'] ?? null) ? ItemsSold::orders($counter, $from, $to, $input['item']) : collect(),
        ]);
    }

    public function history(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $open = $request->query('status') === 'open';
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:40'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'], 'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from'], 'delivered' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'highest', 'lowest'])],
        ]);
        $term = trim((string) ($input['q'] ?? ''));
        $date = $input['date'] ?? null;
        $sort = $input['sort'] ?? 'newest';
        $delivered = (bool) ($input['delivered'] ?? false);

        // One row per order. An order is found by its permanent six-digit number or by the token its customer held; a date narrows to that business day.
        $orders = $counter->rows('pos_orders')
            ->when($open, fn ($query) => $query->whereIn('bill_id', $counter->rows('pos_bills')->where('status', 'open')->select('id')))
            ->when($date, fn ($query) => $query->where('business_date', $date))
            ->when(($input['from'] ?? null) && ($input['to'] ?? null), fn ($query) => $query->whereBetween('business_date', [$input['from'], $input['to']]))
            ->when($delivered, fn ($query) => $query->where('status', 'accepted')->whereNotNull('delivered_at'))
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('order_ref', $term)
                ->orWhereRaw('LOWER(collection_token) = ?', [mb_strtolower($term)])));
        match ($sort) {
            'oldest' => $orders->orderBy('id'),
            'highest' => $orders->orderByDesc('total_minor')->orderByDesc('id'),
            'lowest' => $orders->orderBy('total_minor')->orderByDesc('id'),
            default => $orders->orderByDesc('id'),
        };
        $orders = $orders->simplePaginate(25)->withQueryString();

        $billIds = $orders->pluck('bill_id')->unique();
        $bills = $counter->rows('pos_bills')->whereIn('id', $billIds)->get()->keyBy('id');
        $payments = $counter->rows('pos_payments')->whereIn('bill_id', $billIds)->orderBy('id')->get()->groupBy('bill_id');
        $lines = $counter->rows('pos_order_lines')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id');

        return view('pos.history', [
            'counter' => $counter, 'open' => $open, 'orders' => $orders, 'bills' => $bills, 'payments' => $payments, 'lines' => $lines,
            'term' => $term, 'date' => $date, 'sort' => $sort, 'carry' => array_filter(['from' => $input['from'] ?? null, 'to' => $input['to'] ?? null, 'delivered' => $delivered ? 1 : null]), 'methods' => Counter::METHODS, 'voidProtected' => VoidPassword::isSet($counter),
        ]);
    }

    /** Private reasons for complimentary items. Only the owner may read them; every read is audited. */
    public function complimentary(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch);
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner can review complimentary reasons.');
        $rows = DB::table('pos_line_complimentary as c')
            ->join('pos_order_lines as l', fn ($join) => $join->on('l.restaurant_id', '=', 'c.restaurant_id')->on('l.branch_id', '=', 'c.branch_id')->on('l.id', '=', 'c.order_line_id'))
            ->join('pos_orders as o', fn ($join) => $join->on('o.restaurant_id', '=', 'l.restaurant_id')->on('o.branch_id', '=', 'l.branch_id')->on('o.id', '=', 'l.order_id'))
            ->join('staff as s', fn ($join) => $join->on('s.restaurant_id', '=', 'c.restaurant_id')->on('s.id', '=', 'c.staff_id'))
            ->where('c.restaurant_id', $counter->staff->restaurant_id)->where('c.branch_id', $counter->branch->id)
            ->orderByDesc('c.id')->limit(200)
            ->get(['c.quantity', 'c.reason', 'c.created_at', 'l.product_name', 'l.unit_price_minor', 'o.order_ref', 'o.status', 's.name as staff_name']);
        $counter->audit('complimentary.reviewed', ['rows' => $rows->count()]);

        return view('pos.complimentary', ['counter' => $counter, 'rows' => $rows]);
    }

    public function show(Request $request, string $branch, string $bill, Billing $billing): View
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $record = $billing->bill($counter, $bill);
        $orders = $counter->rows('pos_orders')->where('bill_id', $record->id)->orderBy('id')->get();

        $totals = $billing->totals($counter, $record->id);
        $held = $record->status === 'open' ? Bookings::heldForBill($counter, $record) : null;
        $applied = $held ? min(Bookings::remaining($held), $totals['total_minor']) : 0;
        $settledAdvance = $record->status !== 'open' ? $counter->rows('reservation_advances')->where('applied_bill_id', $record->id)->value('applied_minor') : null;

        return view('pos.bill', [
            'advanceApplied' => $held ? $applied : (int) $settledAdvance, 'amountDue' => $totals['total_minor'] - $applied,
            'counter' => $counter, 'bill' => $record, 'orders' => $orders, 'voidProtected' => VoidPassword::isSet($counter),
            'lines' => $counter->rows('pos_order_lines')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id'),
            'payments' => $counter->rows('pos_payments')->where('bill_id', $record->id)->orderBy('id')->get(),
            'totals' => $totals, 'methods' => Counter::METHODS,
            'paidWith' => $counter->rows('pos_payments')->where('bill_id', $record->id)->where('kind', 'payment')->orderBy('id')->pluck('method')->unique()->values(),
            'waiters' => DB::table('staff')->where('restaurant_id', $counter->staff->restaurant_id)->whereIn('id', $orders->pluck('waiter_id')->filter())->pluck('name', 'id')->all(),
            'customer' => $record->customer_id ? DB::table('customers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $record->customer_id)->first() : null,
            'capture' => Customers::canCapture($counter),
        ]);
    }

    public function status(Request $request, string $branch, string $key): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $record = $counter->rows('pos_requests')->where('request_key', strtolower($key))->where('staff_id', $counter->staff->id)->firstOrFail();

        return $this->result($branch, $record->bill_id, $counter);
    }

    public function submit(Request $request, string $branch, Billing $billing): JsonResponse
    {
        $request->validate(['action' => ['required', Rule::in(['order', 'settle', 'cancel', 'void', 'refund'])]]);
        $action = $request->input('action');
        if (in_array($action, ['order', 'settle'], true)) {
            $this->refusePhoneSale($request, false);
        }
        $counter = $this->counter($request, $branch);
        $money = ['nullable', 'string', Money::INPUT];
        $rules = ['action' => ['required', 'string'], 'key' => ['required', 'uuid']];
        if ($action === 'order') {
            $rules += [
                'mode' => ['required', Rule::in(['pay_first', 'pay_later'])],
                'bill_id' => ['nullable', 'integer', 'min:1'],
                'table_visit_id' => ['nullable', 'integer', 'min:1'], 'guest_request_id' => ['nullable', 'integer', 'min:1'],
                'customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['sometimes', 'boolean'],
                'additional_order' => ['sometimes', 'boolean'], 'visit_label' => ['nullable', 'string', 'max:80'], 'collection_token' => ['nullable', 'string', 'max:40'],
                'lines' => ['required', 'array', 'list', 'max:50'],
                'lines.*' => ['required', 'array:product_id,quantity,note,unit_price_minor,discount,discount_percent,comp,comp_reason'],
                'lines.*.comp' => ['nullable', 'integer', 'min:0', 'max:99'], 'lines.*.comp_reason' => ['nullable', 'string', 'max:300'],
                'lines.*.discount' => $money, 'lines.*.discount_percent' => ['nullable', 'string', 'regex:/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/'],
                'lines.*.product_id' => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
                'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:'.Money::MAX_MINOR],
                'lines.*.note' => ['nullable', 'string', 'max:250'],
                'discount' => $money, 'discount_percent' => ['nullable', 'string', 'regex:/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/'],
                'vat' => $money, 'sd' => $money, 'service' => $money,
                'order_type' => ['nullable', Rule::in(array_keys(Billing::ORDER_TYPES))], 'table_id' => ['nullable', 'integer', 'min:1'],
                'delivery_channel' => ['nullable', Rule::in(array_keys(Billing::DELIVERY_CHANNELS))],
                'waiter_id' => ['nullable', 'integer', 'min:1'], 'order_note' => ['nullable', 'string', 'max:250'],
                'delivery_phone' => ['nullable', 'string', 'max:25'], 'delivery_address' => ['nullable', 'string', 'max:250'],
                'expected_total' => ['required', 'string', Money::INPUT],
            ];
        } else {
            $rules['bill_id'] = ['required', 'integer', 'min:1'];
        }
        if (in_array($action, ['order', 'settle', 'refund'], true)) {
            $rules += [
                'method' => ['nullable', Rule::in(array_keys(Counter::METHODS))],
                'paid_amount' => $money, 'confirmed' => ['sometimes', 'boolean'],
                'reference' => ['nullable', 'string', 'max:120'],
            ];
        }
        if (in_array($action, ['order', 'settle'], true)) {
            $rules += [
                'payments' => ['sometimes', 'array', 'list', 'max:4'], 'payments.*' => ['required', 'array:method,amount,reference,tendered'],
                'payments.*.method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'payments.*.amount' => ['required', 'string', Money::INPUT],
                'payments.*.reference' => ['nullable', 'string', 'max:120'], 'payments.*.tendered' => $money,
            ];
        }
        if (in_array($action, VoidPassword::ACTIONS, true)) {
            $rules += ['void_password' => ['nullable', 'string', 'max:72']];
        }
        if (in_array($action, ['refund', 'cancel', 'void'], true)) {
            $rules += ['kitchen_started' => ['sometimes', 'boolean'], 'stock' => ['nullable', Rule::in(['return', 'waste'])]];
        }
        if ($action === 'refund') {
            $rules += ['amount' => $money];
            $rules += [
                'lines' => ['sometimes', 'array', 'list', 'max:100'], 'lines.*' => ['required', 'array:line_id,quantity'],
                'lines.*.line_id' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            ];
        }
        if (in_array($action, ['cancel', 'void', 'refund'], true)) {
            $rules['reason'] = ['required', 'string', 'max:250'];
        }
        if ($action === 'cancel') {
            $rules['order_id'] = ['required', 'integer', 'min:1'];
        }

        $validated = $request->validate($rules);
        foreach (['table_visit_id', 'guest_request_id', 'bill_id', 'table_id', 'waiter_id', 'order_note', 'order_type', 'delivery_channel', 'delivery_phone', 'delivery_address', 'discount_percent'] as $optional) {
            if (array_key_exists($optional, $validated) && $validated[$optional] === null) {
                unset($validated[$optional]);   // absent and null mean the same thing; keep the idempotency fingerprint stable
            }
        }

        if (in_array($validated['action'], VoidPassword::ACTIONS, true)) {
            abort_unless($counter->can('pos.'.$validated['action']), 403, 'You are not allowed to do this.');
            VoidPassword::check($counter, $validated['void_password'] ?? null);
            unset($validated['void_password']);   // never part of the stored request fingerprint
        }

        return $this->result($branch, $billing->execute($counter, $validated), $counter, $validated['action']);
    }

    /** The small Void pop-up on Order History: PIN and refundable amount only (0 up to what was paid). */
    public function reverse(Request $request, string $branch, string $bill, Billing $billing): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'void_password' => ['nullable', 'string', 'max:72'], 'amount' => ['nullable', 'string', Money::INPUT],
        ]);
        $record = $billing->bill($counter, $bill);
        abort_unless($counter->can($record->status === 'open' ? 'pos.void' : 'pos.refund'), 403, 'You are not allowed to do this.');
        VoidPassword::check($counter, $data['void_password'] ?? null);
        $input = ['action' => 'reverse', 'key' => $data['key'], 'bill_id' => (int) $record->id];
        if ($record->status !== 'open' && filled($data['amount'] ?? null)) {
            $input['amount'] = $data['amount'];
        }
        $billing->execute($counter, $input);

        return to_route('staff.pos.history', $counter->branch)->with('status', 'Order voided.');
    }

    /** Live price check for the cart: the server works out discount, taxes and total so the counter never guesses. */
    public function quote(Request $request, string $branch, Billing $billing): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $money = ['nullable', 'string', Money::INPUT];
        $input = $request->validate([
            'lines' => ['required', 'array', 'list', 'max:50'], 'lines.*' => ['required', 'array:product_id,quantity,discount,discount_percent,comp'], 'lines.*.comp' => ['nullable', 'integer', 'min:0', 'max:99'],
            'lines.*.discount' => $money, 'lines.*.discount_percent' => ['nullable', 'string', 'regex:/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'discount' => $money, 'discount_percent' => ['nullable', 'string', 'regex:/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/'], 'vat' => $money, 'sd' => $money, 'service' => $money,
        ]);
        [, $amounts, $included] = $billing->pricing($counter, $input['lines'], $input, false);
        [$total, $rounding] = $billing->rounded($counter, array_sum($amounts) - 2 * $amounts['discount_minor']);

        return response()->json($amounts + $included + ['rounding_minor' => $rounding, 'total_minor' => $total, 'automatic' => Tax::configured($counter->staff->restaurant_id)]);
    }

    private function result(string $branch, int $bill, Counter $counter, ?string $action = null): JsonResponse
    {
        // the token of the latest order on the bill: the number the customer is given
        $token = $counter->rows('pos_orders')->where('bill_id', $bill)->orderByDesc('id')->value('collection_token');

        $inUse = Tickets::tokensInUse($counter);

        return response()->json(['bill_url' => route('staff.pos.bill', [$branch, $bill]), 'print' => $this->slips($branch, $bill, $counter, $action), 'token' => $token, 'tokens_in_use' => $inUse, 'free_token' => Tickets::freeToken($inUse)]);
    }

    /**
     * Slips to print right after a new order or a settlement: the money receipt once the bill is paid and the branch prints receipts,
     * and the kitchen token for a new order when the branch prints kitchen tickets. Each is its own page, printed one after the other.
     *
     * @return array{receipt: ?string, ticket: ?string}
     */
    private function slips(string $branch, int $bill, Counter $counter, ?string $action): array
    {
        $paid = $counter->rows('pos_bills')->where('id', $bill)->value('status') === 'settled';
        $receipt = in_array($action, ['order', 'settle'], true) && $paid && in_array($counter->branch->receipt_mode, ['printed', 'hybrid'], true)
            ? route('staff.pos.receipt', [$branch, $bill]) : null;
        $order = $action === 'order' ? $counter->rows('pos_orders')->where('bill_id', $bill)->where('status', 'accepted')->orderByDesc('id')->value('id') : null;
        $ticket = $order && $counter->branch->kitchen_output !== 'kds' && $counter->staff->role !== 'waiter'
            ? route('staff.kitchen.ticket', [$branch, $order]) : null;

        return ['receipt' => $receipt, 'ticket' => $ticket];
    }
}
