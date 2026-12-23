<?php

namespace App\Domain\Pos;

use App\Domain\Commercial\ModuleAccess;
use App\Models\Branch;
use App\Models\Staff;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Counter
{
    public const ROLES = ['owner', 'manager', 'cashier'];

    public const METHODS = ['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card', 'other' => 'Other'];

    private function __construct(public readonly Staff $staff, public readonly Branch $branch, private readonly string $area = 'pos') {}

    /**
     * @param  bool|string  $area  'pos' (default), 'tables' (true) where waiters may also open it and the Tables module must be
     *                             granted too, or 'kitchen' (owner, manager, cashier, chef; Kitchen module granted too, no prices shown).
     */
    public static function open(Staff $staff, string $branch, bool|string $area = 'pos'): self
    {
        $area = $area === true ? 'tables' : ($area === false ? 'pos' : $area);
        $outlet = $staff->activeBranches()->findOrFail($branch);
        $modules = app(ModuleAccess::class)->forBranch($staff, $branch);
        $roles = match ($area) {
            'tables' => [...self::ROLES, 'waiter'],
            'kitchen' => ['owner', 'manager', 'cashier', 'chef'],
            'reports' => ['owner', 'manager'],
            'crm' => ['owner', 'manager', 'cashier'],
            'inventory' => ['owner', 'manager', 'chef', 'procurement'],
            'procurement' => ['owner', 'manager', 'procurement', 'chef'],
            'payroll' => ['owner', 'manager', 'hr'],
            'operations' => ['owner'],
            'reservations' => [...self::ROLES, 'waiter'],
            default => self::ROLES,
        };
        abort_unless(
            in_array($staff->role, $roles, true)
                // chefs hold no POS role, so for the kitchen the POS grant is checked on the branch itself
                && (in_array($area, ['kitchen', 'inventory', 'procurement', 'payroll', 'operations'], true) ? app(ModuleAccess::class)->branchHasModule($staff->restaurant_id, (int) $branch, 'pos') : $modules->contains('code', 'pos'))
                && ($area === 'pos' || $modules->contains('code', $area)),
            403,
        );

        return new self($staff, $outlet, $area);
    }

    /** Table pages: the same checks as the counter in service mode (POS and Tables both granted). */
    public static function tables(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'tables');
    }

    public static function reports(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'reports');
    }

    public static function crm(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'crm');
    }

    public static function reservations(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'reservations');
    }

    public static function inventory(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'inventory');
    }

    public static function procurement(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'procurement');
    }

    public static function payroll(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'payroll');
    }

    public static function operations(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'operations');
    }

    public static function kitchen(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, 'kitchen');
    }

    public function service(): bool
    {
        return $this->area === 'tables';
    }

    /** Owners and managers see the management pages; what they may change is decided by can(). */
    public function manages(): bool
    {
        return in_array($this->staff->role, ['owner', 'manager'], true);
    }

    private ?array $modules = null;

    /** The branch's granted module codes, looked up once per counter and not once per bill row. */
    public function hasModule(string $code): bool
    {
        $this->modules ??= app(ModuleAccess::class)->forBranch($this->staff, (string) $this->branch->id)->pluck('code')->all();

        return in_array($code, $this->modules, true);
    }

    private ?array $granted = null;

    public function can(string $permission): bool
    {
        abort_unless(array_key_exists($permission, Permissions::ACTIONS), 500);
        if ($this->staff->role === 'owner') {
            return true;
        }
        $this->granted ??= DB::table('role_permissions')->where('restaurant_id', $this->staff->restaurant_id)
            ->where('role', $this->staff->role)->pluck('allowed', 'permission')->map(fn ($allowed) => (bool) $allowed)->all();

        return $this->granted[$permission] ?? Permissions::default($this->staff->role, $permission);
    }

    /** The business day this moment belongs to: Asia/Dhaka clock minus the branch's owner-set cut-off (decision D13). */
    public function businessDate(): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->branch->business_day_cutoff ?? '00:00'));

        return now('Asia/Dhaka')->subHours($hour)->subMinutes($minute)->toDateString();
    }

    /** @return array{0:string,1:int} business date and the next short order number for it. Call inside locked(). */
    public function nextOrderNumber(): array
    {
        $date = $this->businessDate();
        $counter = $this->rows('pos_order_counters')->where('business_date', $date)->lockForUpdate()->first();
        if ($counter) {
            $number = (int) $counter->last_number + 1;
            $this->rows('pos_order_counters')->where('business_date', $date)->update(['last_number' => $number]);
        } else {
            $number = 1;
            DB::table('pos_order_counters')->insert($this->scope() + ['business_date' => $date, 'last_number' => 1]);
        }

        return [$date, $number];
    }

    /** A permanent six-digit order number, unique inside the restaurant. Call inside locked(). */
    public function newOrderRef(): string
    {
        do {
            $ref = (string) random_int(100000, 999999);
        } while (DB::table('pos_orders')->where('restaurant_id', $this->staff->restaurant_id)->where('order_ref', $ref)->exists());

        return $ref;
    }

    public function locked(callable $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            if (DB::getDriverName() === 'sqlite') {
                // SQLite has no row locks, and Laravel starts its transactions IMMEDIATE only on PHP 8.4+. Taking the write lock
                // with the first statement stops two cashiers from both reading and then colliding on their first write.
                DB::table('branches')->where('restaurant_id', $this->staff->restaurant_id)->where('id', $this->branch->id)->update(['id' => $this->branch->id]);
            }
            $branch = Branch::query()->where('restaurant_id', $this->staff->restaurant_id)->lockForUpdate()->findOrFail($this->branch->id);
            $counter = self::open($this->staff->fresh(), (string) $branch->id, $this->area);

            return $operation($counter);
        }, 5);
    }

    public function scope(): array
    {
        return ['restaurant_id' => $this->staff->restaurant_id, 'branch_id' => $this->branch->id];
    }

    public function rows(string $table): Builder
    {
        return DB::table($table)->where($this->scope());
    }

    public function methods(): array
    {
        return $this->branch->pos_payment_methods ?? ['cash'];
    }

    public function audit(string $event, array $details): void
    {
        DB::table('pos_audit_events')->insert($this->scope() + [
            'staff_id' => $this->staff->id, 'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
