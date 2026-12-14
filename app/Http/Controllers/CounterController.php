<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Kitchen\Tickets;
use App\Domain\Pos\Billing;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Menu;
use App\Domain\Pos\Money;
use App\Domain\Pos\Tax;
use App\Domain\Reservations\Bookings;
use App\Domain\Tables\Floor;
use App\Support\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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

    /** A new sale is taken on a tablet, computer or POS terminal, never on a phone. Waiter table service keeps working on phones. */
    private function refusePhoneSale(Request $request, bool $page): void
    {
        $service = $request->user('staff')->role === 'waiter' || $request->hasAny(['table_visit', 'guest_request', 'table_visit_id', 'guest_request_id']);
        if (! $service && Device::isPhone($request)) {
            abort($page ? response()->view('pos.phone-locked', [], 403) : response()->json(['message' => 'Sales are taken on a tablet, computer or POS terminal, not on a phone.'], 403));
        }
    }

    public function index(Request $request, string $branch, Billing $billing): View
    {
        $counter = $this->counter($request, $branch);
        $this->refusePhoneSale($request, true);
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

        return view('pos.counter', [
            'counter' => $counter, 'visit' => $visit, 'methods' => Counter::METHODS,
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

        return response()->json(['categories' => $categories, 'products' => $products->items(), 'more' => $products->hasMorePages()]);
    }

    /** Orders the kitchen marked ready and nobody has served yet (waiters see only their own tables). */
    public function ready(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch, $request->user('staff')->role === 'waiter');
        abort_unless($counter->can('orders.deliver'), 403);

        return view('pos.ready', ['counter' => $counter, 'tickets' => Tickets::toServe($counter)]);
    }

    public function serve(Request $request, string $branch, string $order): RedirectResponse
    {
        $counter = Counter::open($request->user('staff'), $branch, $request->user('staff')->role === 'waiter');
        $line = $request->validate(['line' => ['nullable', 'integer', 'min:1']])['line'] ?? null;
        $counter->locked(fn (Counter $locked) => Tickets::serve($locked, (int) $order, $line));

        return to_route('staff.pos.ready', $branch);
    }

    public function customer(Request $request, string $branch, string $bill): RedirectResponse
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $input = $request->validate(['customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['sometimes', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Customers::attachToBill($locked, (int) $bill, $input));

        return to_route('staff.pos.bill', [$branch, $bill])->with('status', 'Customer saved on this bill.');
    }

    public function history(Request $request, string $branch): View
    {
        $counter = Counter::open($request->user('staff'), $branch);
        $open = $request->query('status') === 'open';

        return view('pos.history', [
            'counter' => $counter, 'open' => $open,
            'bills' => $counter->rows('pos_bills')->when($open, fn ($query) => $query->where('status', 'open'))
                ->latest('id')->simplePaginate(25)->withQueryString(),
        ]);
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
            'counter' => $counter, 'bill' => $record, 'orders' => $orders,
            'lines' => $counter->rows('pos_order_lines')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id'),
            'payments' => $counter->rows('pos_payments')->where('bill_id', $record->id)->orderBy('id')->get(),
            'totals' => $totals, 'methods' => Counter::METHODS,
            'paidWith' => $counter->rows('pos_payments')->where('bill_id', $record->id)->where('kind', 'payment')->orderBy('id')->pluck('method')->unique()->values(),
            'customer' => $record->customer_id ? DB::table('customers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $record->customer_id)->first() : null,
            'capture' => Customers::canCapture($counter),
        ]);
    }

    public function status(Request $request, string $branch, string $key): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $record = $counter->rows('pos_requests')->where('request_key', strtolower($key))->where('staff_id', $counter->staff->id)->firstOrFail();

        return $this->result($branch, $record->bill_id);
    }

    public function submit(Request $request, string $branch, Billing $billing): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $request->validate(['action' => ['required', Rule::in(['order', 'settle', 'cancel', 'void', 'refund'])]]);
        $action = $request->input('action');
        if (in_array($action, ['order', 'settle'], true)) {
            $this->refusePhoneSale($request, false);
        }
        $money = ['nullable', 'string', Money::INPUT];
        $rules = ['action' => ['required', 'string'], 'key' => ['required', 'uuid']];
        if ($action === 'order') {
            $rules += [
                'mode' => ['required', Rule::in(['pay_first', 'pay_later'])],
                'bill_id' => ['nullable', 'integer', 'min:1'],
                'table_visit_id' => ['nullable', 'integer', 'min:1'], 'guest_request_id' => ['nullable', 'integer', 'min:1'],
                'customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['sometimes', 'boolean'],
                'visit_label' => ['nullable', 'string', 'max:80'], 'collection_token' => ['nullable', 'string', 'max:40'],
                'lines' => ['required', 'array', 'list', 'max:50'],
                'lines.*' => ['required', 'array:product_id,quantity,note,unit_price_minor'],
                'lines.*.product_id' => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
                'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:'.Money::MAX_MINOR],
                'lines.*.note' => ['nullable', 'string', 'max:250'],
                'discount' => $money, 'vat' => $money, 'sd' => $money, 'service' => $money,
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
        foreach (['table_visit_id', 'guest_request_id', 'bill_id'] as $optional) {
            if (array_key_exists($optional, $validated) && $validated[$optional] === null) {
                unset($validated[$optional]);   // absent and null mean the same thing; keep the idempotency fingerprint stable
            }
        }

        return $this->result($branch, $billing->execute($counter, $validated));
    }

    /** Live price check for the cart: the server works out discount, taxes and total so the counter never guesses. */
    public function quote(Request $request, string $branch, Billing $billing): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        $money = ['nullable', 'string', Money::INPUT];
        $input = $request->validate([
            'lines' => ['required', 'array', 'list', 'max:50'], 'lines.*' => ['required', 'array:product_id,quantity'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'discount' => $money, 'vat' => $money, 'sd' => $money, 'service' => $money,
        ]);
        [, $amounts, $included] = $billing->pricing($counter, $input['lines'], $input, false);

        return response()->json($amounts + $included + ['total_minor' => array_sum($amounts) - 2 * $amounts['discount_minor'], 'automatic' => Tax::configured($counter->staff->restaurant_id)]);
    }

    private function result(string $branch, int $bill): JsonResponse
    {
        return response()->json(['bill_url' => route('staff.pos.bill', [$branch, $bill])]);
    }
}
