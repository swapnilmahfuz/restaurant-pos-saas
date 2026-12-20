<?php

namespace App\Http\Controllers;

use App\Domain\Kitchen\OrderFlow;
use App\Domain\Kitchen\Tickets;
use App\Domain\Pos\Counter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class KitchenController
{
    public function index(Request $request, string $branch): View
    {
        $counter = Counter::kitchen($request->user('staff'), $branch);

        $view = array_key_exists((string) $request->query('view'), OrderFlow::VIEWS) ? $request->query('view') : 'active';
        $tickets = Tickets::board($counter, $view);

        return view('kitchen.index', [
            'counter' => $counter, 'tickets' => $tickets, 'view' => $view, 'counts' => Tickets::counts($counter), 'payments' => Tickets::payments($counter, $tickets),
            'staff' => DB::table('staff')->where('restaurant_id', $counter->staff->restaurant_id)->whereIn('id', $tickets->pluck('delivered_by')->filter()->unique())->pluck('name', 'id'),
        ]);
    }

    private function flow(Request $request, string $branch, callable $action): RedirectResponse
    {
        $counter = Counter::kitchen($request->user('staff'), $branch);
        $input = $request->validate(['op' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'], 'view' => ['nullable', Rule::in(array_keys(OrderFlow::VIEWS))], 'reason' => ['nullable', 'string', 'min:3', 'max:250']]);
        $counter->locked(fn (Counter $locked) => $action($locked, $input));

        return to_route('staff.kitchen.index', [$branch, 'view' => $input['view'] ?? 'active'])->with('status', 'Saved.');
    }

    public function line(Request $request, string $branch, string $order, string $line): RedirectResponse
    {
        $ready = $request->validate(['ready' => ['required', 'boolean']])['ready'];

        return $this->flow($request, $branch, fn (Counter $c, array $i) => OrderFlow::setLine($c, (int) $order, (int) $line, (bool) $ready, (int) $i['version'], $i['op']));
    }

    public function confirmReady(Request $request, string $branch, string $order): RedirectResponse
    {
        return $this->flow($request, $branch, fn (Counter $c, array $i) => OrderFlow::confirmReady($c, (int) $order, (int) $i['version'], $i['op']));
    }

    public function deliver(Request $request, string $branch, string $order): RedirectResponse
    {
        return $this->flow($request, $branch, fn (Counter $c, array $i) => OrderFlow::deliver($c, (int) $order, (int) $i['version'], $i['op']));
    }

    public function reopen(Request $request, string $branch, string $order): RedirectResponse
    {
        return $this->flow($request, $branch, function (Counter $c, array $i) use ($order) {
            if (! filled($i['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'Write why the order is reopened.']);
            }
            OrderFlow::reopen($c, (int) $order, $i['reason'], (int) $i['version'], $i['op']);
        });
    }

    public function advance(Request $request, string $branch, string $order, string $to): RedirectResponse
    {
        $counter = Counter::kitchen($request->user('staff'), $branch);
        abort_if($counter->branch->kitchen_output === 'print', 403, 'This branch uses printed tickets only.');
        $counter->locked(fn (Counter $locked) => Tickets::advance($locked, (int) $order, $to));

        return to_route('staff.kitchen.index', $branch);
    }

    public function ticket(Request $request, string $branch, string $order): View
    {
        $counter = Counter::kitchen($request->user('staff'), $branch);
        abort_if($counter->branch->kitchen_output === 'kds', 404);

        $ticket = Tickets::ticket($counter, $order);
        // the first print is the original; every later print is a DUPLICATE
        $duplicate = $counter->rows('pos_orders')->where('id', $ticket->id)->whereNull('ticket_printed_at')->update(['ticket_printed_at' => now()]) === 0;

        return view('kitchen.ticket', ['counter' => $counter, 'ticket' => $ticket, 'duplicate' => $duplicate]);
    }
}
