<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 hardening (decisions D7 to D13). Additive only: no existing column or row is dropped.
 */
return new class extends Migration
{
    private const CHECKS = [
        'pos_bills' => [
            'pos_bills_mode_check' => "mode IN ('pay_first','pay_later')",
            'pos_bills_status_check' => "status IN ('open','settled','voided','refunded')",
        ],
        'pos_orders' => [
            'pos_orders_status_check' => "status IN ('accepted','cancelled','refunded')",
            'pos_orders_prep_check' => "preparation_status IN ('queued','preparing','ready','served','cancelled')",
        ],
        'pos_payments' => [
            'pos_payments_kind_check' => "kind IN ('payment','refund')",
            'pos_payments_method_check' => "method IN ('cash','bkash','nagad','card','other')",
        ],
        'branches' => [
            'branches_pos_mode_check' => "pos_billing_mode IN ('pay_first','pay_later')",
        ],
    ];

    public function up(): void
    {
        // D7: owner-configurable permissions per restaurant and role. No row means "use the built-in default".
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('role', 20);
            $table->string('permission', 40);
            $table->boolean('allowed');
            $table->timestamps();
            $table->primary(['restaurant_id', 'role', 'permission']);
        });

        // D13: business-day cut-off set by the owner for each branch (Asia/Dhaka wall clock).
        Schema::table('branches', function (Blueprint $table) {
            $table->string('business_day_cutoff', 5)->default('00:00');
        });

        // D9: short daily order number per branch.
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->date('business_date')->default('1970-01-01');
            $table->unsignedInteger('day_number')->default(0);
        });
        Schema::create('pos_order_counters', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->date('business_date');
            $table->unsignedInteger('last_number');
            $table->primary(['restaurant_id', 'branch_id', 'business_date']);
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        $this->backfillOrderNumbers();

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'branch_id', 'business_date', 'day_number'], 'pos_orders_daily_number');
        });

        // D10: orders of already refunded bills are marked refunded.
        DB::table('pos_orders')->where('status', 'accepted')
            ->whereIn('bill_id', DB::table('pos_bills')->where('status', 'refunded')->select('id'))
            ->update(['status' => 'refunded']);

        // D12: database-level value checks. SQLite cannot add a check to an existing table; production is MariaDB/MySQL.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::CHECKS as $table => $checks) {
                foreach ($checks as $name => $expression) {
                    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
                }
            }
        }
    }

    private function backfillOrderNumbers(): void
    {
        $last = [];
        DB::table('pos_orders')->orderBy('id')->select('id', 'restaurant_id', 'branch_id', 'created_at')->each(function ($order) use (&$last) {
            $date = Carbon::parse($order->created_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
            $key = $order->restaurant_id.'|'.$order->branch_id.'|'.$date;
            $last[$key] = ($last[$key] ?? 0) + 1;
            DB::table('pos_orders')->where('id', $order->id)->update(['business_date' => $date, 'day_number' => $last[$key]]);
        });
        foreach ($last as $key => $number) {
            [$restaurant, $branch, $date] = explode('|', $key);
            DB::table('pos_order_counters')->insert(['restaurant_id' => $restaurant, 'branch_id' => $branch, 'business_date' => $date, 'last_number' => $number]);
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::CHECKS as $table => $checks) {
                foreach (array_keys($checks) as $name) {
                    DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
                }
            }
        }
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropUnique('pos_orders_daily_number');
        });
        Schema::dropIfExists('pos_order_counters');
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn(['business_date', 'day_number']));
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('business_day_cutoff'));
        Schema::dropIfExists('role_permissions');
    }
};
