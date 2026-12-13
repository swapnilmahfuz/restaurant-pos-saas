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

    private function __construct(public readonly Staff $staff, public readonly Branch $branch, private readonly bool $service = false) {}

    /**
     * @param  bool  $service  Table service: waiters may also open it, and the Tables module must be granted too.
     */
    public static function open(Staff $staff, string $branch, bool $service = false): self
    {
        $outlet = $staff->activeBranches()->findOrFail($branch);
        $modules = app(ModuleAccess::class)->forBranch($staff, $branch);
        abort_unless(
            in_array($staff->role, $service ? [...self::ROLES, 'waiter'] : self::ROLES, true)
                && $modules->contains('code', 'pos')
                && (! $service || $modules->contains('code', 'tables')),
            403,
        );

        return new self($staff, $outlet, $service);
    }

    /** Table pages: the same checks as the counter in service mode (POS and Tables both granted). */
    public static function tables(Staff $staff, string $branch): self
    {
        return self::open($staff, $branch, true);
    }

    public function service(): bool
    {
        return $this->service;
    }

    /** Owners and managers see the management pages; what they may change is decided by can(). */
    public function manages(): bool
    {
        return in_array($this->staff->role, ['owner', 'manager'], true);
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

    public function locked(callable $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            if (DB::getDriverName() === 'sqlite') {
                // SQLite has no row locks, and Laravel starts its transactions IMMEDIATE only on PHP 8.4+. Taking the write lock
                // with the first statement stops two cashiers from both reading and then colliding on their first write.
                DB::table('branches')->where('restaurant_id', $this->staff->restaurant_id)->where('id', $this->branch->id)->update(['id' => $this->branch->id]);
            }
            $branch = Branch::query()->where('restaurant_id', $this->staff->restaurant_id)->lockForUpdate()->findOrFail($this->branch->id);
            $counter = self::open($this->staff->fresh(), (string) $branch->id, $this->service);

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
