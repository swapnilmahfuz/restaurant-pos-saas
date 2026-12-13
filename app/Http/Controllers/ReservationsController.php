<?php

namespace App\Http\Controllers;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reservations\Bookings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReservationsController
{
    private function counter(Request $request, string $branch, string $permission = 'reservations.view'): Counter
    {
        $counter = Counter::reservations($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    private function back(string $branch, int|string $id, string $message): RedirectResponse
    {
        return to_route('staff.reservations.show', [$branch, $id])->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $input['date'] ?? Bookings::now()->toDateString();

        return view('reservations.index', [
            'counter' => $counter, 'date' => $date, 'list' => Bookings::day($counter, $date), 'statuses' => Bookings::STATUSES,
            'tables' => $counter->rows('dining_tables')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'capacity']),
        ]);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:25'],
            'party_size' => ['required', 'integer', 'min:1', 'max:500'], 'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'], 'table_id' => ['required', 'integer', 'min:1'], 'notes' => ['nullable', 'string', 'max:250'],
        ];
    }

    public function store(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.manage');
        $input = $request->validate($this->rules());
        $id = $counter->locked(fn (Counter $locked) => Bookings::save($locked, null, $input));

        return $this->back($branch, $id, 'Reservation saved.');
    }

    public function show(Request $request, string $branch, string $reservation): View
    {
        $counter = $this->counter($request, $branch);
        $row = Bookings::find($counter, $reservation);

        return view('reservations.show', [
            'counter' => $counter, 'reservation' => $row, 'statuses' => Bookings::STATUSES, 'advance' => Bookings::advance($counter, $row->id),
            'events' => Bookings::events($counter, $row->id), 'methods' => Counter::METHODS,
            'table' => $counter->rows('dining_tables')->where('id', $row->table_id)->first(),
            'tables' => $counter->rows('dining_tables')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'capacity']),
            'bill' => $row->table_visit_id ? $counter->rows('pos_bills')->where('table_visit_id', $row->table_visit_id)->value('id') : null,
        ]);
    }

    public function update(Request $request, string $branch, string $reservation): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.manage');
        $input = $request->validate($this->rules());
        $counter->locked(fn (Counter $locked) => Bookings::save($locked, (int) $reservation, $input));

        return $this->back($branch, $reservation, 'Reservation updated.');
    }

    public function move(Request $request, string $branch, string $reservation, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.manage');
        $input = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Bookings::move($locked, (int) $reservation, $action, $input['reason'] ?? null));

        return $this->back($branch, $reservation, 'Reservation updated.');
    }

    public function seat(Request $request, string $branch, string $reservation): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.manage');
        $counter->locked(fn (Counter $locked) => Bookings::seat($locked, (int) $reservation));

        return $this->back($branch, $reservation, 'Guests seated. The table visit is open.');
    }

    public function advance(Request $request, string $branch, string $reservation): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.advance');
        $input = $request->validate([
            'amount' => ['required', 'string', Money::INPUT], 'method' => ['required', Rule::in(array_keys(Counter::METHODS))],
            'reference' => ['nullable', 'string', 'max:120'], 'confirmed' => ['sometimes', 'boolean'],
        ]);
        $counter->locked(fn (Counter $locked) => Bookings::takeAdvance($locked, (int) $reservation, $input));

        return $this->back($branch, $reservation, 'Advance recorded.');
    }

    public function release(Request $request, string $branch, string $reservation, string $kind): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reservations.refund');
        $input = $request->validate([
            'amount' => ['required', 'string', Money::INPUT], 'reason' => ['required', 'string', 'max:250'],
            'reference' => ['nullable', 'string', 'max:120'], 'confirmed' => ['sometimes', 'boolean'],
        ]);
        $counter->locked(fn (Counter $locked) => Bookings::release($locked, (int) $reservation, $kind === 'refund' ? 'refunded' : 'forfeited', $input));

        return $this->back($branch, $reservation, $kind === 'refund' ? 'Advance refund recorded.' : 'Advance kept and recorded.');
    }
}
