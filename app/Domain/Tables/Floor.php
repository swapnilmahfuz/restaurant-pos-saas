<?php

namespace App\Domain\Tables;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Billing;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Menu;
use App\Domain\Pos\Money;
use App\Models\Staff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tables, table visits, waiter assignment and guest QR requests (Phase 2).
 *
 * Every mutating method must run inside Counter::locked(): that re-checks the staff member's access and holds the branch
 * lock, so two staff members cannot, for example, open the same table or accept the same guest request twice.
 */
final class Floor
{
    /** type => [label, default capacity] */
    public const TYPES = ['single' => ['Single', 1], 'two_seater' => ['2-Seater', 2], 'four_seater' => ['4-Seater', 4], 'family' => ['Family', 6]];

    public static function hasModule(Counter $counter): bool
    {
        return $counter->hasModule('tables');
    }

    public static function newToken(): string
    {
        return Str::random(43);   // 256 bits from random_int: unpredictable and unrelated to any database id
    }

    /** The address a table QR points to. APP_URL is used so printed codes do not depend on the staff member's host name. */
    public static function guestUrl(string $token): string
    {
        return rtrim((string) config('app.url'), '/').route('guest.table', $token, false);
    }

    public static function table(Counter $counter, int|string $id): object
    {
        return $counter->rows('dining_tables')->where('id', $id)->firstOrFail();
    }

    public static function event(Counter $counter, int $table, string $event, array $details = []): void
    {
        self::record($counter->scope(), $table, $counter->staff->id, $event, $details);
    }

    public static function record(array $scope, int $table, ?int $staff, string $event, array $details = []): void
    {
        DB::table('table_events')->insert($scope + [
            'table_id' => $table, 'staff_id' => $staff, 'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ tables

    public static function save(Counter $counter, ?int $id, array $input): int
    {
        abort_unless($counter->can('tables.manage'), 403);
        $values = ['code' => $input['code'], 'type' => Plan::typeFor((int) $input['capacity']), 'capacity' => (int) $input['capacity'], 'section' => $input['section'] ?? null, 'shape' => $input['shape'] ?? 'square'];
        $areaId = isset($input['area_id']) ? (int) $input['area_id'] : null;
        if ($areaId !== null) {
            abort_unless($counter->rows('floor_areas')->where('id', $areaId)->exists(), 404);
        }
        try {
            if ($id === null) {
                $id = DB::table('dining_tables')->insertGetId($counter->scope() + $values + [
                    'is_active' => true, 'public_token' => self::newToken(), 'qr_version' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
                self::event($counter, $id, 'table.created', $values);
                $areaId ??= $counter->rows('floor_areas')->orderBy('floor_id')->orderBy('position')->orderBy('id')->value('id');
                if ($areaId !== null) {
                    Plan::place($counter, $id, (int) $areaId);
                }

                return $id;
            }
            $before = (array) self::table($counter, $id);
            $counter->rows('dining_tables')->where('id', $id)->update($values + ['updated_at' => now()]);
            self::event($counter, $id, 'table.updated', ['from' => array_intersect_key($before, $values), 'to' => $values]);
            $areaId ??= $before['area_id'];
            if ($areaId !== null && (int) $areaId !== (int) $before['area_id']) {
                Plan::place($counter, $id, (int) $areaId);
            } elseif ($before['shape'] !== $values['shape'] || (int) $before['capacity'] !== $values['capacity']) {
                Plan::refit($counter, $id);
            }

            return $id;
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'This branch already has a table with this code.']);
        }
    }

    public static function setActive(Counter $counter, int $id, bool $active): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $table = $counter->rows('dining_tables')->where('id', $id)->lockForUpdate()->firstOrFail();
        if ((bool) $table->is_active === $active) {
            return;
        }
        if (! $active) {
            abort_if($counter->rows('table_visits')->where('table_id', $id)->where('status', 'open')->exists(), 409, 'This table has an open visit. Close the visit first.');
            $counter->rows('guest_requests')->where('table_id', $id)->where('status', 'pending')->update([
                'customer_name' => null, 'customer_phone' => null, 'marketing_consent' => false, 'status' => 'rejected', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'decision_reason' => 'Table deactivated',
            ]);
        }
        $counter->rows('dining_tables')->where('id', $id)->update(['is_active' => $active, 'updated_at' => now()]);
        self::event($counter, $id, $active ? 'table.activated' : 'table.deactivated');
    }

    /** Replace the QR token: the old printed code stops working at once. */
    public static function regenerateQr(Counter $counter, int $id): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $table = $counter->rows('dining_tables')->where('id', $id)->lockForUpdate()->firstOrFail();
        $counter->rows('dining_tables')->where('id', $id)->update(['public_token' => self::newToken(), 'qr_version' => $table->qr_version + 1, 'updated_at' => now()]);
        self::event($counter, $id, $table->public_token === null ? 'qr.enabled' : 'qr.regenerated', ['version' => $table->qr_version + 1]);
    }

    public static function revokeQr(Counter $counter, int $id): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $table = $counter->rows('dining_tables')->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($table->public_token === null) {
            return;
        }
        $counter->rows('dining_tables')->where('id', $id)->update(['public_token' => null, 'updated_at' => now()]);
        self::event($counter, $id, 'qr.revoked', ['version' => $table->qr_version]);
    }

    public static function setGuestOrdering(Counter $counter, bool $enabled): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        if ((bool) $counter->branch->guest_ordering_enabled !== $enabled) {
            $counter->branch->forceFill(['guest_ordering_enabled' => $enabled])->save();
            $counter->audit('tables.guest_ordering', ['enabled' => $enabled]);
        }
    }

    // ------------------------------------------------------------------ visits

    public static function openVisit(Counter $counter, int $table, ?int $guests, string $source = 'staff'): int
    {
        abort_unless($counter->can('tables.visits'), 403);

        return self::startVisit($counter, $table, $guests, $source);
    }

    /** Seats a reservation: opens the visit with no extra permission check (Bookings has already checked tables.visits). */
    public static function startVisitFor(Counter $counter, int $table, int $guests, string $source): int
    {
        return self::startVisit($counter, $table, $guests, $source);
    }

    private static function startVisit(Counter $counter, int $table, ?int $guests, string $source): int
    {
        $row = $counter->rows('dining_tables')->where('id', $table)->lockForUpdate()->firstOrFail();
        abort_unless($row->is_active, 409, 'This table is not active.');
        abort_if($counter->rows('table_visits')->where('table_id', $table)->where('status', 'open')->exists(), 409, 'This table already has an open visit.');
        try {
            $visit = DB::table('table_visits')->insertGetId($counter->scope() + [
                'table_id' => $table, 'status' => 'open', 'active_table_id' => $table, 'guests' => $guests, 'source' => $source,
                'opened_by' => $counter->staff->id, 'opened_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This table already has an open visit.');
        }
        self::event($counter, $table, 'visit.opened', ['visit_id' => $visit, 'source' => $source]);

        return $visit;
    }

    public static function visit(Counter $counter, int|string $id): object
    {
        return $counter->rows('table_visits')->where('id', $id)->firstOrFail();
    }

    /** Manual close: only when nothing is owed. An open bill that holds no active order is voided with the visit. */
    public static function closeVisit(Counter $counter, int $id): void
    {
        abort_unless($counter->can('tables.visits'), 403);
        $visit = $counter->rows('table_visits')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($visit->status === 'open', 409, 'This visit is already closed.');
        $bill = $counter->rows('pos_bills')->where('table_visit_id', $id)->lockForUpdate()->first();
        if ($bill && $bill->status === 'open') {
            abort_if($counter->rows('pos_orders')->where('bill_id', $bill->id)->where('status', 'accepted')->exists(), 409, 'Settle or void the bill before closing this visit.');
            $counter->rows('pos_bills')->where('id', $bill->id)->update(['status' => 'voided', 'updated_at' => now()]);
            $counter->audit('bill.void', ['bill_id' => $bill->id, 'reason' => 'Visit closed with no active orders']);
        }
        self::finish($counter, $visit);
    }

    /** Called by Billing after a bill is settled or voided. */
    public static function closeForBill(Counter $counter, int $bill): void
    {
        $visit = $counter->rows('table_visits')->whereIn('id', $counter->rows('pos_bills')->where('id', $bill)->whereNotNull('table_visit_id')->select('table_visit_id'))
            ->where('status', 'open')->lockForUpdate()->first();
        if ($visit) {
            self::finish($counter, $visit);
        }
    }

    private static function finish(Counter $counter, object $visit): void
    {
        $counter->rows('table_visits')->where('id', $visit->id)->update(['status' => 'closed', 'active_table_id' => null, 'closed_by' => $counter->staff->id, 'closed_at' => now()]);
        $counter->rows('table_visit_waiters')->where('visit_id', $visit->id)->whereNull('ended_at')->update(['ended_at' => now()]);
        self::event($counter, $visit->table_id, 'visit.closed', ['visit_id' => $visit->id]);
        $counter->rows('reservations')->where('table_visit_id', $visit->id)->where('status', 'seated')->update(['status' => 'completed', 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ waiters

    /** Assign (or, with null, unassign) the waiter serving a visit. History rows are kept. */
    public static function assignWaiter(Counter $counter, int $id, ?int $waiter): void
    {
        abort_unless($counter->can('tables.visits'), 403);
        self::changeWaiter($counter, $id, $waiter);
    }

    /** A waiter takes a visit nobody is serving. */
    public static function claimVisit(Counter $counter, int $id): void
    {
        abort_unless($counter->staff->role === 'waiter' && $counter->can('tables.order'), 403);
        $visit = $counter->rows('table_visits')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($visit->waiter_id === null, 409, 'Another waiter is already serving this table.');
        self::changeWaiter($counter, $id, $counter->staff->id);
    }

    private static function changeWaiter(Counter $counter, int $id, ?int $waiter): void
    {
        $visit = $counter->rows('table_visits')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($visit->status === 'open', 409, 'This visit is closed.');
        if ($waiter !== null) {
            $eligible = Staff::query()->where('restaurant_id', $counter->staff->restaurant_id)->where('role', 'waiter')->where('is_active', true)
                ->whereHas('branches', fn ($branches) => $branches->whereKey($counter->branch->id)->where('branches.is_active', true)->where('branches.approval_status', 'approved'))
                ->whereKey($waiter)->exists();
            abort_unless($eligible, 422, 'Choose an active waiter assigned to this branch.');
        }
        if ((int) $visit->waiter_id === (int) $waiter) {
            return;
        }
        $counter->rows('table_visit_waiters')->where('visit_id', $id)->whereNull('ended_at')->update(['ended_at' => now()]);
        if ($waiter !== null) {
            DB::table('table_visit_waiters')->insert($counter->scope() + ['visit_id' => $id, 'waiter_id' => $waiter, 'assigned_by' => $counter->staff->id, 'started_at' => now()]);
        }
        $counter->rows('table_visits')->where('id', $id)->update(['waiter_id' => $waiter]);
        self::event($counter, $visit->table_id, 'visit.waiter_changed', ['visit_id' => $id, 'from' => $visit->waiter_id, 'to' => $waiter]);
    }

    // ------------------------------------------------------------------ guest side (no staff member)

    public const MAX_PENDING_PER_TABLE = 5;

    /**
     * The table behind a QR token, or null for every kind of failure (unknown, revoked, regenerated, inactive table, branch or
     * restaurant not live, module not granted, guest ordering off). Callers show one generic message so nothing leaks.
     */
    public static function resolve(string $token): ?object
    {
        if (! preg_match('/\A[A-Za-z0-9]{43}\z/', $token)) {
            return null;
        }
        $table = DB::table('dining_tables as t')->join('branches as b', fn ($join) => $join->on('b.restaurant_id', '=', 't.restaurant_id')->on('b.id', '=', 't.branch_id'))
            ->where('t.public_token', $token)->where('t.is_active', true)->where('b.guest_ordering_enabled', true)
            ->select('t.*', 'b.name as branch_name', 'b.pos_billing_mode')->first();
        if (! $table) {
            return null;
        }
        $access = app(ModuleAccess::class);
        if (! $access->branchHasModule($table->restaurant_id, $table->branch_id, 'pos') || ! $access->branchHasModule($table->restaurant_id, $table->branch_id, 'tables')) {
            return null;
        }
        $table->restaurant_name = DB::table('restaurants')->where('id', $table->restaurant_id)->value('name');

        return $table;
    }

    /** Store a guest request. It is only a request: no bill, order, payment, kitchen ticket or stock is touched. */
    public static function submitGuest(object $table, string $key, array $items, ?string $note, array $customer = []): array
    {
        return DB::transaction(function () use ($table, $key, $items, $note, $customer) {
            DB::table('dining_tables')->where('restaurant_id', $table->restaurant_id)->where('id', $table->id)->lockForUpdate()->first();
            $scope = ['restaurant_id' => $table->restaurant_id, 'branch_id' => $table->branch_id];
            $existing = DB::table('guest_requests')->where($scope)->where('request_key', $key)->first();
            if ($existing) {
                abort_unless((int) $existing->table_id === (int) $table->id, 409);

                return [(string) $existing->request_key, false];
            }
            abort_if(DB::table('guest_requests')->where($scope)->where('table_id', $table->id)->where('status', 'pending')->count() >= self::MAX_PENDING_PER_TABLE,
                429, 'Several orders from this table are already waiting. Please ask the staff.');
            $menu = Menu::forBranch($table->restaurant_id, $table->branch_id)->whereIn('p.id', array_keys($items))->get()->keyBy('id');
            $lines = [];
            foreach ($items as $product => $item) {
                $row = $menu->get($product);
                if (! $row) {
                    throw ValidationException::withMessages(['items' => 'An item is no longer available. Please reload the menu.']);
                }
                $lines[] = $scope + ['product_id' => $row->id, 'product_name' => $row->name, 'unit_price_minor' => $row->price_minor, 'quantity' => $item['quantity'], 'note' => $item['note']];
            }
            $request = DB::table('guest_requests')->insertGetId($scope + ['table_id' => $table->id, 'request_key' => $key, 'status' => 'pending', 'note' => $note, 'created_at' => now(),
                'customer_name' => $customer['name'] ?? null, 'customer_phone' => $customer['phone'] ?? null, 'marketing_consent' => (bool) ($customer['consent'] ?? false)]);
            DB::table('guest_request_lines')->insert(array_map(fn ($line) => $line + ['request_id' => $request], $lines));

            return [$key, true];
        }, 5);
    }

    public static function guestRequest(object $table, string $key): ?object
    {
        return DB::table('guest_requests')->where('restaurant_id', $table->restaurant_id)->where('branch_id', $table->branch_id)
            ->where('table_id', $table->id)->where('request_key', $key)->first();
    }

    // ------------------------------------------------------------------ guest requests

    public static function pendingCount(Counter $counter): int
    {
        return $counter->rows('guest_requests')->where('status', 'pending')->count();
    }

    /** Staff confirm they saw the guests at the table. Needed before any acceptance. */
    public static function verify(Counter $counter, int $id): void
    {
        abort_unless($counter->can('tables.requests'), 403);
        $request = self::pending($counter, $id);
        abort_unless($counter->rows('dining_tables')->where('id', $request->table_id)->where('is_active', true)->exists(), 409, 'This table is not active.');
        if ($request->verified_by === null) {
            $counter->rows('guest_requests')->where('id', $id)->update(['verified_by' => $counter->staff->id, 'verified_at' => now()]);
            self::event($counter, $request->table_id, 'request.verified', ['request_id' => $id]);
        }
    }

    public static function reject(Counter $counter, int $id, ?string $reason): void
    {
        abort_unless($counter->can('tables.requests'), 403);
        $request = self::pending($counter, $id);
        $counter->rows('guest_requests')->where('id', $id)->update(['customer_name' => null, 'customer_phone' => null, 'marketing_consent' => false, 'status' => 'rejected', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'decision_reason' => $reason]);
        self::event($counter, $request->table_id, 'request.rejected', ['request_id' => $id, 'reason' => $reason]);
    }

    /**
     * Pay Later acceptance: the order joins the table's open visit (opened here if the table is free). Pay First requests are
     * accepted only by the counter payment itself, so the kitchen never receives an unpaid order.
     */
    public static function accept(Counter $counter, int $id): int
    {
        abort_unless($counter->can('tables.requests') && $counter->can('tables.order'), 403);
        abort_unless($counter->branch->pos_billing_mode === 'pay_later', 409, 'This branch is Pay First. Take the payment at the counter to accept the request.');
        $request = self::pending($counter, $id);
        abort_if($request->verified_by === null, 409, 'Confirm that you checked the guests at the table first.');

        $lines = self::currentLines($counter, $id);
        $visit = $counter->rows('table_visits')->where('table_id', $request->table_id)->where('status', 'open')->lockForUpdate()->first();
        $visitId = $visit?->id ?? self::startVisit($counter, $request->table_id, null, 'guest');
        $subtotal = array_sum(array_map(fn ($line) => $line['unit_price_minor'] * $line['quantity'], $lines));

        return app(Billing::class)->execute($counter, [
            'action' => 'order', 'key' => self::acceptanceKey($id), 'mode' => 'pay_later',
            'table_visit_id' => $visitId, 'guest_request_id' => $id,
            'expected_total' => Money::display($subtotal), 'lines' => $lines,
        ]);
    }

    /** Lines of a request re-priced at the branch's current prices; refuses if something is no longer sold here. */
    public static function currentLines(Counter $counter, int $id): array
    {
        $menu = Menu::available($counter)->get()->keyBy('id');
        $request = $counter->rows('guest_requests')->where('id', $id)->firstOrFail();
        $rows = $counter->rows('guest_request_lines')->where('request_id', $id)->orderBy('id')->get();
        $missing = $rows->filter(fn ($row) => ! $menu->has($row->product_id))->pluck('product_name');
        abort_if($missing->isNotEmpty(), 409, 'No longer available: '.$missing->unique()->implode(', ').'. Reject the request and ask the guest to order again.');

        $lines = [];
        foreach ($rows as $index => $row) {
            $note = trim($row->note.($index === 0 && $request->note ? ' | Table note: '.$request->note : ''), ' |');
            $lines[] = ['product_id' => (int) $row->product_id, 'quantity' => (int) $row->quantity, 'unit_price_minor' => (int) $menu[$row->product_id]->price_minor, 'note' => $note === '' ? null : Str::limit($note, 250, '')];
        }

        return $lines;
    }

    private static function pending(Counter $counter, int $id): object
    {
        $request = $counter->rows('guest_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($request->status === 'pending', 409, 'This request was already decided.');

        return $request;
    }

    /** A fixed idempotency key per request, so a repeated acceptance can never create a second order. */
    private static function acceptanceKey(int $id): string
    {
        $hash = sha1('guest-request-acceptance|'.$id);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }
}
