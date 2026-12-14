<?php

namespace App\Http\Controllers;

use App\Domain\Kitchen\Tickets;
use App\Domain\Pos\Counter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class KitchenController
{
    public function index(Request $request, string $branch): View
    {
        $counter = Counter::kitchen($request->user('staff'), $branch);

        return view('kitchen.index', ['counter' => $counter, 'tickets' => Tickets::board($counter)]);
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

        return view('kitchen.ticket', ['counter' => $counter, 'ticket' => Tickets::ticket($counter, $order)]);
    }
}
