<?php

namespace App\Domain\Retention;

use App\Domain\Commercial\CommercialAudit;
use App\Models\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Scheduled data retention: customer anonymisation (D36) and expired trial clean-up. Runs without a signed-in user. */
final class Retention
{
    public const CUSTOMER_YEARS = 2;

    /**
     * Anonymises production customers with no settled visit for two years (a customer who never visited counts from the day
     * they were saved). Name and phone are removed, consent is withdrawn with a consent record, bills and totals stay.
     */
    public static function anonymiseCustomers(): int
    {
        $cutoff = now()->subYears(self::CUSTOMER_YEARS);
        $total = 0;
        $restaurants = Restaurant::query()->where('tenant_type', 'production')->whereNull('purged_at')->pluck('id');
        foreach ($restaurants as $restaurant) {
            DB::table('customers as c')->where('c.restaurant_id', $restaurant)->whereNull('c.anonymized_at')->where('c.created_at', '<', $cutoff)
                ->whereNotExists(fn ($visit) => $visit->selectRaw('1')->from('pos_bills as b')
                    ->whereColumn('b.restaurant_id', 'c.restaurant_id')->whereColumn('b.customer_id', 'c.id')
                    ->where(fn ($recent) => $recent->where('b.settled_at', '>=', $cutoff)->orWhereIn('b.status', ['open', 'held'])))
                ->orderBy('c.id')->select('c.id', 'c.marketing_consent')->chunkById(200, function ($customers) use ($restaurant, &$total): void {
                    DB::transaction(function () use ($customers, $restaurant, &$total): void {
                        foreach ($customers as $customer) {
                            if ($customer->marketing_consent) {
                                DB::table('customer_consents')->insert([
                                    'restaurant_id' => $restaurant, 'customer_id' => $customer->id, 'consent' => false, 'source' => 'system', 'staff_id' => null, 'branch_id' => null, 'created_at' => now(),
                                ]);
                            }
                            DB::table('customers')->where('restaurant_id', $restaurant)->where('id', $customer->id)
                                ->update(['name' => null, 'phone' => null, 'marketing_consent' => false, 'anonymized_at' => now(), 'updated_at' => now()]);
                            $total++;
                        }
                        CommercialAudit::record('customer.retention', null, Restaurant::query()->find($restaurant), details: ['customers' => $customers->pluck('id')->all()]);
                    });
                }, 'c.id', 'id');
        }

        return $total;
    }

    /**
     * Deletes the data of trials that ended more than their retention days ago (default 10, set per trial by the Super Admin).
     * The restaurant row stays as a tombstone (purged_at) so the central audit trail keeps its references.
     */
    public static function purgeTrials(): int
    {
        $purged = 0;
        $due = Restaurant::query()->where('tenant_type', 'trial')->whereNull('purged_at')->whereNotNull('access_expires_at')
            ->whereRaw('access_expires_at < ?', [now()])->get()
            ->filter(fn (Restaurant $trial) => $trial->access_expires_at->copy()->addDays($trial->trial_retention_days)->lte(now()));
        $tables = collect(Schema::getTableListing(schemaQualified: false))
            ->reject(fn (string $table) => in_array($table, ['restaurants', 'commercial_audit_events', 'migrations'], true) || ! Schema::hasColumn($table, 'restaurant_id'))->values()->all();
        foreach ($due as $trial) {
            DB::transaction(function () use ($trial, $tables): void {
                // children first: a table still referenced by another is retried on the next pass, so no foreign key is ever switched off
                for ($pending = $tables, $pass = 0; $pending !== [] && $pass < 40; $pass++) {
                    $pending = array_values(array_filter($pending, function (string $table) use ($trial): bool {
                        try {
                            DB::transaction(fn () => DB::table($table)->where('restaurant_id', $trial->id)->delete());   // a savepoint: a refused delete leaves the rest intact

                            return false;
                        } catch (QueryException) {
                            return true;
                        }
                    }));
                }
                throw_if($pending !== [], new RuntimeException('Trial data could not be fully deleted: '.implode(', ', $pending)));
                $trial->forceFill(['is_active' => false, 'purged_at' => now()])->save();
                CommercialAudit::record('trial.purged', null, $trial, details: ['retention_days' => $trial->trial_retention_days]);
            });
            $purged++;
        }

        return $purged;
    }
}
