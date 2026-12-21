<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The salary password. One password for the restaurant, separate from the login and void passwords, so salary figures stay
 * hidden even when the owner's screen is left open at the counter. Unlocking lasts a few minutes of inactivity per person;
 * five wrong tries block salary for fifteen minutes. Every unlock, failure and change is audited.
 */
final class Salary
{
    public const MAX_TRIES = 5;

    public const BLOCK_MINUTES = 15;

    public const MINUTES = [1, 5, 10, 15];

    public static function row(int $restaurant): ?object
    {
        return DB::table('payroll_policies')->where('restaurant_id', $restaurant)->first();
    }

    /** May this person ever see salary? The owner always; the HR role always; a manager when the owner allows it. */
    public static function allowed(Counter $counter): bool
    {
        $role = $counter->staff->role;
        if (in_array($role, ['owner', 'hr'], true) || $counter->can('payroll.salary')) {
            return true;
        }

        return $role === 'manager' && (bool) (self::row($counter->staff->restaurant_id)->manager_sees_salary ?? true);
    }

    /** Allowed to see salary and has unlocked it. Every salary figure on screen and in a download goes through this. */
    public static function visible(Counter $counter): bool
    {
        return self::allowed($counter) && self::open($counter);
    }

    public static function isSet(int $restaurant): bool
    {
        return self::row($restaurant)?->salary_lock_hash !== null;
    }

    /** Is salary visible to the signed-in person right now? Each look slides the inactivity timer. */
    public static function open(?Counter $counter = null): bool
    {
        $staff = $counter?->staff ?? auth('staff')->user();
        if (! $staff || ! self::isSet((int) $staff->restaurant_id)) {
            return false;
        }
        $until = (int) session('hr_salary_until', 0);
        if ($until <= now()->getTimestamp() || (int) session('hr_salary_staff') !== (int) $staff->id) {
            return false;
        }
        session(['hr_salary_until' => now()->getTimestamp() + self::minutes((int) $staff->restaurant_id) * 60]);

        return true;
    }

    public static function minutes(int $restaurant): int
    {
        return (int) (self::row($restaurant)->salary_lock_minutes ?? 5);
    }

    /** Seconds left before the screen locks itself, 0 when locked. */
    public static function left(): int
    {
        return max(0, (int) session('hr_salary_until', 0) - now()->getTimestamp());
    }

    /** Called outside a transaction on purpose: a failed try must be counted even though it ends in an error. */
    public static function unlock(Counter $counter, string $password): void
    {
        abort_unless(self::allowed($counter), 403, 'You are not allowed to see salary.');
        $restaurant = $counter->staff->restaurant_id;
        $row = self::row($restaurant);
        if ($row?->salary_lock_hash === null) {
            throw ValidationException::withMessages(['password' => 'No salary password is set yet. The owner sets it in HR settings.']);
        }
        if ($row->lock_blocked_until && Carbon::parse($row->lock_blocked_until)->isFuture()) {
            throw ValidationException::withMessages(['password' => 'Too many wrong tries. Salary is blocked for a while. Try again later.']);
        }
        if (! Hash::check($password, $row->salary_lock_hash)) {
            $failures = (int) $row->lock_failures + 1;
            $blocked = $failures >= self::MAX_TRIES;
            DB::table('payroll_policies')->where('restaurant_id', $restaurant)->update(['lock_failures' => $blocked ? 0 : $failures, 'lock_blocked_until' => $blocked ? now()->addMinutes(self::BLOCK_MINUTES) : $row->lock_blocked_until]);
            $counter->audit($blocked ? 'salary.blocked' : 'salary.failed', ['tries' => $failures]);
            throw ValidationException::withMessages(['password' => $blocked ? 'Too many wrong tries. Salary is blocked for '.self::BLOCK_MINUTES.' minutes.' : 'Wrong salary password. '.(self::MAX_TRIES - $failures).' tries left.']);
        }
        DB::table('payroll_policies')->where('restaurant_id', $restaurant)->update(['lock_failures' => 0, 'lock_blocked_until' => null]);
        session(['hr_salary_until' => now()->getTimestamp() + self::minutes($restaurant) * 60, 'hr_salary_staff' => $counter->staff->id]);
        $counter->audit('salary.unlocked', []);
    }

    public static function lock(): void
    {
        session()->forget(['hr_salary_until', 'hr_salary_staff']);
    }

    /** Owner only. The current salary password, or the owner's login password when none is set or it was forgotten, proves who asks. */
    public static function change(Counter $counter, ?string $current, ?string $login, string $new): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner sets the salary password.');
        $row = self::row($counter->staff->restaurant_id);
        $viaLogin = filled($login);
        $proved = $viaLogin ? Hash::check($login, (string) $counter->staff->password) : ($row?->salary_lock_hash !== null && filled($current) && Hash::check($current, $row->salary_lock_hash));
        if (! $proved) {
            throw ValidationException::withMessages([$viaLogin ? 'login_password' : 'current' => $viaLogin ? 'Your login password is wrong.' : 'The current salary password is wrong.']);
        }
        if (Hash::check($new, (string) $counter->staff->password)) {
            throw ValidationException::withMessages(['new' => 'The salary password must be different from your login password.']);
        }
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], ['salary_lock_hash' => Hash::make($new), 'lock_failures' => 0, 'lock_blocked_until' => null, 'updated_by' => $counter->staff->id, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);
        $counter->audit($viaLogin ? 'salary.password_reset' : 'salary.password_changed', []);
        session(['hr_salary_until' => now()->getTimestamp() + self::minutes($counter->staff->restaurant_id) * 60, 'hr_salary_staff' => $counter->staff->id]);
    }

    public static function saveAccess(Counter $counter, bool $managerSees, int $minutes): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner changes this.');
        abort_unless(in_array($minutes, self::MINUTES, true), 422);
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], ['manager_sees_salary' => $managerSees, 'salary_lock_minutes' => $minutes, 'updated_by' => $counter->staff->id, 'updated_at' => now(), 'created_at' => now()]);
        $counter->audit('salary.access_saved', ['manager_sees_salary' => $managerSees, 'minutes' => $minutes]);
    }

    public static function recent(Counter $counter, int $limit = 12)
    {
        return DB::table('pos_audit_events as a')->join('staff as s', 's.id', '=', 'a.staff_id')->where('a.restaurant_id', $counter->staff->restaurant_id)->where('a.event', 'like', 'salary.%')
            ->orderByDesc('a.id')->limit($limit)->get(['a.event', 'a.created_at', 's.name', 's.role']);
    }
}
