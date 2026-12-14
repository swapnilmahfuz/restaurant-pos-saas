<?php

namespace App\Domain\Integrations;

use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Owner-only registry of outside connections. Everything starts disabled; a paid one needs an approved cost before it can be enabled. */
final class Registry
{
    public const KINDS = [
        'payment_gateway' => 'Payment gateway', 'messaging' => 'SMS or messaging', 'attendance_device' => 'Attendance device',
        'accounting' => 'Accounting export', 'weather' => 'Weather feed',
    ];

    private static function guard(Counter $counter): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
    }

    public static function all(Counter $counter)
    {
        self::guard($counter);

        return DB::table('integrations')->where('restaurant_id', $counter->staff->restaurant_id)->orderBy('label')->get();
    }

    public static function one(Counter $counter, int|string $id): object
    {
        self::guard($counter);

        return DB::table('integrations')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', (int) $id)->first() ?? abort(404);
    }

    /** @return string the signing secret, shown to the owner once */
    public static function create(Counter $counter, array $input): string
    {
        self::guard($counter);
        $restaurant = $counter->staff->restaurant_id;
        if (! empty($input['branch_id'])) {
            abort_unless($counter->staff->activeBranches()->whereKey($input['branch_id'])->exists(), 404);
        }
        $secret = Str::random(48);
        DB::table('integrations')->insert([
            'restaurant_id' => $restaurant, 'branch_id' => $input['branch_id'] ?? null, 'kind' => $input['kind'], 'provider' => $input['provider'], 'label' => $input['label'],
            'public_id' => Str::lower(Str::random(32)), 'secret' => Crypt::encryptString($secret), 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $counter->audit('integration.created', ['kind' => $input['kind'], 'provider' => $input['provider']]);

        return $secret;
    }

    public static function rotate(Counter $counter, int $id): string
    {
        $row = self::one($counter, $id);
        $secret = Str::random(48);
        DB::table('integrations')->where('id', $row->id)->update(['secret' => Crypt::encryptString($secret), 'updated_at' => now()]);
        $counter->audit('integration.secret_rotated', ['integration_id' => $row->id]);

        return $secret;
    }

    /** A cost change always withdraws the earlier approval. */
    public static function setCost(Counter $counter, int $id, bool $paid, ?int $monthlyMinor): void
    {
        $row = self::one($counter, $id);
        if ($paid && $monthlyMinor === null) {
            throw ValidationException::withMessages(['monthly_cost' => 'Enter the monthly cost of a paid connection.']);
        }
        DB::table('integrations')->where('id', $row->id)->update([
            'is_paid' => $paid, 'monthly_cost_minor' => $paid ? $monthlyMinor : null, 'cost_approved_by' => null, 'cost_approved_at' => null,
            'status' => $paid ? 'disabled' : $row->status, 'updated_at' => now(),
        ]);
        $counter->audit('integration.cost_set', ['integration_id' => $row->id, 'paid' => $paid, 'monthly_cost_minor' => $monthlyMinor]);
    }

    public static function approveCost(Counter $counter, int $id): void
    {
        $row = self::one($counter, $id);
        abort_unless($row->is_paid && $row->monthly_cost_minor !== null, 409, 'This connection has no paid cost to approve.');
        DB::table('integrations')->where('id', $row->id)->update(['cost_approved_by' => $counter->staff->id, 'cost_approved_at' => now(), 'updated_at' => now()]);
        $counter->audit('integration.cost_approved', ['integration_id' => $row->id, 'monthly_cost_minor' => $row->monthly_cost_minor]);
    }

    public static function toggle(Counter $counter, int $id, bool $enable): void
    {
        $row = self::one($counter, $id);
        abort_if($enable && $row->is_paid && ! $row->cost_approved_at, 409, 'A paid connection needs its monthly cost approved before it is enabled.');
        if ($enable && $row->is_paid && $row->status !== 'enabled') {
            // the Super Admin's monthly ceiling covers every enabled paid connection of the restaurant together; no ceiling set means none allowed
            $cap = DB::table('restaurants')->where('id', $row->restaurant_id)->lockForUpdate()->value('paid_connection_cap_minor');
            $running = (int) DB::table('integrations')->where('restaurant_id', $row->restaurant_id)->where('is_paid', true)->where('status', 'enabled')->sum('monthly_cost_minor');
            abort_if($cap === null || $running + (int) $row->monthly_cost_minor > (int) $cap, 409, 'The monthly limit for paid connections set by the platform does not allow this one. Ask the platform administrator.');
        }
        DB::table('integrations')->where('id', $row->id)->update(['status' => $enable ? 'enabled' : 'disabled', 'updated_at' => now()]);
        $counter->audit($enable ? 'integration.enabled' : 'integration.disabled', ['integration_id' => $row->id]);
    }

    /** Read-only for the owner: the platform ceiling and what enabled paid connections already use. */
    public static function cap(Counter $counter): array
    {
        self::guard($counter);
        $restaurant = $counter->staff->restaurant_id;

        return [
            'cap' => DB::table('restaurants')->where('id', $restaurant)->value('paid_connection_cap_minor'),
            'used' => (int) DB::table('integrations')->where('restaurant_id', $restaurant)->where('is_paid', true)->where('status', 'enabled')->sum('monthly_cost_minor'),
        ];
    }

    public static function events(Counter $counter, int $id)
    {
        $row = self::one($counter, $id);

        return DB::table('integration_events')->where('restaurant_id', $row->restaurant_id)->where('integration_id', $row->id)->orderByDesc('id')->limit(100)->get();
    }
}
