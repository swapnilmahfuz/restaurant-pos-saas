<?php

namespace App\Domain\Pos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * A second password for cancelling an order, voiding a bill and refunding money. The owner sets it for the whole restaurant;
 * whoever does one of these actions (the owner too) types it. It is separate from every sign-in password. While none is set the
 * actions keep working with their permissions only, and the owner is told so.
 */
final class VoidPassword
{
    public const ACTIONS = ['cancel', 'void', 'refund'];

    private const ATTEMPTS = 5;

    private const WINDOW = 300;

    public static function isSet(Counter $counter): bool
    {
        return DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->whereNotNull('void_password')->exists();
    }

    /** Stop the request unless the right password was typed. Runs before the change starts, so a refusal leaves no trace except the audit entry. */
    public static function check(Counter $counter, mixed $given): void
    {
        $hash = DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->value('void_password');
        if ($hash === null) {
            return;
        }
        $key = 'void-password:'.$counter->staff->restaurant_id.':'.$counter->staff->id;
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            $counter->audit('void_password.locked', []);
            throw ValidationException::withMessages(['void_password' => 'Too many wrong void passwords. Wait a few minutes and try again.']);
        }
        if (! is_string($given) || $given === '' || ! Hash::check($given, $hash)) {
            RateLimiter::hit($key, self::WINDOW);
            $counter->audit('void_password.failed', []);
            throw ValidationException::withMessages(['void_password' => 'The void password is missing or wrong.']);
        }
        RateLimiter::clear($key);
    }

    /** Owner only, and only after the owner types their own sign-in password again. */
    public static function set(Counter $counter, string $password): void
    {
        DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->update(['void_password' => Hash::make($password), 'void_password_set_at' => now()]);
        $counter->audit('void_password.set', []);
    }
}
