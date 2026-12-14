<?php

namespace App\Domain\Reservations;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Crm\Customers;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Tables\Floor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reservations, table conflict checks, arrival/seating and advance payments. Times are Asia/Dhaka wall-clock times.
 * An advance is money held for the guest, not a sale: sales are recognised once, when the visit's bill is settled, and the advance
 * is applied against that bill. Refunds and keeping (forfeiting) an advance are decided by staff with a reason, because the
 * owner's refund policy is not decided yet (decision D40).
 */
final class Bookings
{
    public const TZ = 'Asia/Dhaka';

    public const STATUSES = ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'arrived' => 'Arrived', 'seated' => 'Seated', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No-show'];

    /** Statuses that still hold the table for their time slot. */
    public const HOLDING = ['pending', 'confirmed', 'arrived', 'seated'];

    private const NEXT = [
        'confirm' => [['pending'], 'confirmed'],
        'arrive' => [['pending', 'confirmed'], 'arrived'],
        'cancel' => [['pending', 'confirmed', 'arrived'], 'cancelled'],
        'no_show' => [['pending', 'confirmed'], 'no_show'],
    ];

    public static function remaining(object $advance): int
    {
        return (int) $advance->amount_minor - (int) $advance->applied_minor - (int) $advance->refunded_minor - (int) $advance->forfeited_minor;
    }

    /** @return Collection<int,object> reservations whose slot starts on the given Dhaka date */
    public static function day(Counter $counter, string $date)
    {
        return DB::table('reservations as r')->leftJoin('dining_tables as t', fn ($join) => $join->on('t.restaurant_id', '=', 'r.restaurant_id')->on('t.id', '=', 'r.table_id'))
            ->leftJoin('reservation_advances as a', 'a.reservation_id', '=', 'r.id')
            ->where('r.restaurant_id', $counter->staff->restaurant_id)->where('r.branch_id', $counter->branch->id)
            ->where('r.starts_at', '>=', $date.' 00:00:00')->where('r.starts_at', '<=', $date.' 23:59:59')
            ->orderBy('r.starts_at')->orderBy('r.id')
            ->get(['r.*', 't.code as table_code', 'a.amount_minor', 'a.applied_minor', 'a.refunded_minor', 'a.forfeited_minor', 'a.method as advance_method']);
    }

    public static function find(Counter $counter, int|string $id, bool $lock = false): object
    {
        $query = $counter->rows('reservations')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public static function advance(Counter $counter, int $reservation, bool $lock = false): ?object
    {
        $query = $counter->rows('reservation_advances')->where('reservation_id', $reservation);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public static function events(Counter $counter, int $reservation)
    {
        return DB::table('reservation_advance_events as e')->join('staff as s', fn ($join) => $join->on('s.restaurant_id', '=', 'e.restaurant_id')->on('s.id', '=', 'e.staff_id'))
            ->where('e.restaurant_id', $counter->staff->restaurant_id)->where('e.branch_id', $counter->branch->id)->where('e.reservation_id', $reservation)
            ->orderBy('e.id')->get(['e.*', 's.name as staff_name']);
    }

    public static function now(): Carbon
    {
        return now(self::TZ);
    }

    /** Rows holding the table in an overlapping slot. */
    private static function conflicts(Counter $counter, int $table, string $start, string $end, ?int $ignore)
    {
        return $counter->rows('reservations')->where('table_id', $table)->whereIn('status', self::HOLDING)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->when($ignore, fn ($query) => $query->where('id', '!=', $ignore))->lockForUpdate();
    }

    public static function save(Counter $counter, ?int $id, array $input): int
    {
        abort_unless($counter->can('reservations.manage'), 403);
        $table = $counter->rows('dining_tables')->where('id', $input['table_id'])->lockForUpdate()->first();
        if (! $table || ! $table->is_active) {
            throw ValidationException::withMessages(['table_id' => 'Choose an active table of this branch.']);
        }
        if ((int) $input['party_size'] > (int) $table->capacity) {
            throw ValidationException::withMessages(['party_size' => "Table {$table->code} seats {$table->capacity}. Choose a bigger table or a smaller party."]);
        }
        $start = Carbon::parse($input['date'].' '.$input['time'], self::TZ);
        $end = $start->copy()->addMinutes((int) $counter->branch->reservation_minutes);
        $existing = $id === null ? null : self::find($counter, $id, true);
        if ($existing) {
            abort_unless(in_array($existing->status, ['pending', 'confirmed', 'arrived'], true), 409, 'This reservation can no longer be changed.');
        }
        $changedSlot = ! $existing || $existing->starts_at !== $start->format('Y-m-d H:i:s') || (int) $existing->table_id !== (int) $table->id;
        if ($changedSlot && $start->lt(self::now()->subMinutes(5))) {
            throw ValidationException::withMessages(['time' => 'The reservation time has already passed.']);
        }
        if ($changedSlot && ($clash = self::conflicts($counter, (int) $table->id, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $id)->first())) {
            throw ValidationException::withMessages(['table_id' => "Table {$table->code} is already reserved for {$clash->name} from ".substr($clash->starts_at, 11, 5).' to '.substr($clash->ends_at, 11, 5).'.']);
        }
        $values = [
            'name' => trim($input['name']), 'phone' => Customers::phone($input['phone'] ?? null), 'party_size' => (int) $input['party_size'],
            'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $existing && ! $changedSlot ? $existing->ends_at : $end->format('Y-m-d H:i:s'),
            'table_id' => (int) $table->id, 'notes' => filled($input['notes'] ?? null) ? trim($input['notes']) : null,
        ];
        if ($existing === null) {
            $id = DB::table('reservations')->insertGetId($counter->scope() + $values + ['status' => 'pending', 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
            $counter->audit('reservation.created', ['reservation_id' => $id, 'table_id' => $table->id, 'starts_at' => $values['starts_at'], 'party_size' => $values['party_size']]);
        } else {
            $counter->rows('reservations')->where('id', $id)->update($values + ['updated_at' => now()]);
            $counter->audit('reservation.updated', ['reservation_id' => $id, 'table_id' => $table->id, 'starts_at' => $values['starts_at'], 'party_size' => $values['party_size']]);
        }

        return $id;
    }

    /** confirm, arrive, cancel (reason required) and no_show. */
    public static function move(Counter $counter, int $id, string $action, ?string $reason): void
    {
        abort_unless($counter->can('reservations.manage'), 403);
        [$from, $to] = self::NEXT[$action] ?? abort(404);
        $row = self::find($counter, $id, true);
        abort_unless(in_array($row->status, $from, true), 409, 'This reservation cannot move to that status from "'.$row->status.'".');
        if (in_array($action, ['cancel', 'no_show'], true) && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Write the reason.']);
        }
        $values = ['status' => $to, 'updated_at' => now()];
        if ($action === 'arrive') {
            $values['arrived_at'] = now();
        }
        if ($reason !== null) {
            $values['status_reason'] = trim($reason);
        }
        $counter->rows('reservations')->where('id', $id)->update($values);
        $counter->audit('reservation.'.$to, ['reservation_id' => $id, 'reason' => $reason]);
    }

    /** Opens a table visit for an arrived party. The table must be free and the Tables module granted. */
    public static function seat(Counter $counter, int $id): int
    {
        abort_unless($counter->can('reservations.manage') && $counter->can('tables.visits'), 403);
        abort_unless(app(ModuleAccess::class)->branchHasModule($counter->staff->restaurant_id, $counter->branch->id, 'tables'), 409, 'The Tables module is not available for this branch.');
        $row = self::find($counter, $id, true);
        abort_unless($row->status === 'arrived', 409, 'Mark the guests as arrived before seating them.');
        $visit = Floor::startVisitFor($counter, (int) $row->table_id, (int) $row->party_size, 'booking');
        $counter->rows('reservations')->where('id', $id)->update(['status' => 'seated', 'table_visit_id' => $visit, 'seated_at' => now(), 'updated_at' => now()]);
        $counter->audit('reservation.seated', ['reservation_id' => $id, 'visit_id' => $visit, 'table_id' => $row->table_id]);

        return $visit;
    }

    // ------------------------------------------------------------------ advances

    public static function takeAdvance(Counter $counter, int $id, array $input): void
    {
        abort_unless($counter->can('reservations.advance'), 403);
        $row = self::find($counter, $id, true);
        abort_unless(in_array($row->status, ['pending', 'confirmed', 'arrived', 'seated'], true), 409, 'An advance can only be taken for a live reservation.');
        abort_if(self::advance($counter, $id, true), 409, 'This reservation already has an advance.');
        $amount = Money::minor($input['amount']);
        $method = $input['method'] ?? null;
        if ($amount < 1 || ! in_array($method, $counter->methods(), true) || ($method !== 'cash' && blank($input['reference'] ?? null)) || ! ($input['confirmed'] ?? false)) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount, choose an enabled method, add a reference for non-cash payments and confirm that you received the money.']);
        }
        DB::table('reservation_advances')->insert($counter->scope() + [
            'reservation_id' => $id, 'amount_minor' => $amount, 'method' => $method, 'reference' => $input['reference'] ?? null,
            'received_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::event($counter, $id, 'received', $amount, $method, null, $input['reference'] ?? null);
    }

    /** @param string $kind refunded|forfeited */
    public static function release(Counter $counter, int $id, string $kind, array $input): void
    {
        abort_unless($counter->can('reservations.refund'), 403);
        $row = self::find($counter, $id, true);
        $advance = self::advance($counter, $id, true) ?? abort(404);
        abort_if($kind === 'forfeited' && in_array($row->status, ['pending', 'confirmed', 'arrived', 'seated'], true), 409, 'An advance can only be kept after the reservation is cancelled, a no-show or completed.');
        $amount = Money::minor($input['amount']);
        if ($amount < 1 || $amount > self::remaining($advance) || blank($input['reason'] ?? null) || ! ($input['confirmed'] ?? false)
            || ($kind === 'refunded' && $advance->method !== 'cash' && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount no bigger than what is left of the advance, write the reason, add a reference for non-cash refunds and confirm.']);
        }
        $column = $kind === 'refunded' ? 'refunded_minor' : 'forfeited_minor';
        $counter->rows('reservation_advances')->where('id', $advance->id)->update([$column => (int) $advance->{$column} + $amount, 'updated_at' => now()]);
        self::event($counter, $id, $kind, $amount, $advance->method, null, $input['reference'] ?? null, trim($input['reason']));
    }

    /** The advance still held for the reservation seated on this bill's visit, or null. Call inside locked(). */
    public static function heldForBill(Counter $counter, object $bill): ?object
    {
        if ($bill->table_visit_id === null) {
            return null;
        }
        $reservation = $counter->rows('reservations')->where('table_visit_id', $bill->table_visit_id)->first();
        $advance = $reservation ? self::advance($counter, (int) $reservation->id, true) : null;

        return $advance && self::remaining($advance) > 0 ? $advance : null;
    }

    public static function applyToBill(Counter $counter, object $advance, int $bill, int $amount): void
    {
        $counter->rows('reservation_advances')->where('id', $advance->id)->update(['applied_minor' => (int) $advance->applied_minor + $amount, 'applied_bill_id' => $bill, 'updated_at' => now()]);
        self::event($counter, (int) $advance->reservation_id, 'applied', $amount, $advance->method, $bill, null);
    }

    private static function event(Counter $counter, int $reservation, string $event, int $amount, ?string $method, ?int $bill, ?string $reference, ?string $reason = null): void
    {
        DB::table('reservation_advance_events')->insert($counter->scope() + [
            'reservation_id' => $reservation, 'event' => $event, 'amount_minor' => $amount, 'method' => $method, 'bill_id' => $bill,
            'reason' => $reason ?? $reference, 'staff_id' => $counter->staff->id, 'created_at' => now(),
        ]);
        $counter->audit('advance.'.$event, ['reservation_id' => $reservation, 'amount_minor' => $amount, 'method' => $method, 'bill_id' => $bill]);
    }

    /** Cash that came in or went out as advances in a UTC window; applied advances are not cash movements (the cash was counted when received). */
    public static function cashMovement(Counter $counter, string $start, string $end): array
    {
        $sum = fn (string $event) => (int) $counter->rows('reservation_advance_events')->where('event', $event)->where('method', 'cash')->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum('amount_minor');

        return ['in' => $sum('received'), 'refunded' => $sum('refunded')];
    }
}
