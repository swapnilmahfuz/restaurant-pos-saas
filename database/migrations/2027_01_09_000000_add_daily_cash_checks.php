<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Checking (Rimjhim rules): the cashier types the starting cash, Bank POS, bKash, Other Payments and Savings by hand and counts
 * the drawer; the server adds sales and cash expenses. One row per business day, or per shift when the branch uses shifts.
 * Additive only: the older cash_closings table stays as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('shifts_enabled')->default(false);
            $table->json('shifts')->nullable();                                         // [{"name":"Morning","start":"06:00","end":"14:00"}]
            $table->unsignedBigInteger('cash_tolerance_minor')->default(10000);
        });

        Schema::create('daily_cash_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->date('business_date');
            $table->unsignedTinyInteger('shift_order')->default(0);                     // 0 = the whole day, 1.. = the branch's shifts in order
            $table->string('shift_name', 40)->nullable();
            $table->unsignedBigInteger('starting_minor')->default(0);
            $table->unsignedBigInteger('bank_minor')->default(0);
            $table->unsignedBigInteger('bkash_minor')->default(0);
            $table->unsignedBigInteger('other_minor')->default(0);
            $table->unsignedBigInteger('savings_minor')->default(0);
            $table->unsignedBigInteger('others_minor')->default(0);                     // coins, vouchers and so on
            $table->json('counts');                                                      // {"1000": 0, "500": 2, ...}
            $table->string('explanation', 300)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('last_op')->nullable();                                         // a repeated save with the same key changes nothing
            $table->string('status', 8)->default('draft');                              // draft | closed
            $table->json('snapshot')->nullable();                                        // the figures fixed when it was closed
            $table->foreignId('updated_by');
            $table->foreignId('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('reopened_count')->default(0);
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'business_date', 'shift_order'], 'daily_cash_unique');
            foreach (['updated_by', 'closed_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE daily_cash_checks ADD CONSTRAINT daily_cash_status_chk CHECK (status IN ('draft','closed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_cash_checks');
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['shifts_enabled', 'shifts', 'cash_tolerance_minor']));
    }
};
