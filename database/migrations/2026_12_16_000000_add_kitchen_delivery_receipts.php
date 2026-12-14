<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 3: kitchen tickets (preparation timestamps), item delivery, receipt settings and secure receipt tokens. Additive only. */
return new class extends Migration
{
    private const CHECKS = [
        'branches' => [
            'branches_kitchen_output_check' => "kitchen_output IN ('kds','print','both')",
            'branches_receipt_mode_check' => "receipt_mode IN ('printed','digital','hybrid')",
            'branches_receipt_width_check' => 'receipt_width IN (58, 80)',
        ],
    ];

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('kitchen_output', 5)->default('kds');
            $table->string('receipt_mode', 8)->default('hybrid');
            $table->unsignedSmallInteger('receipt_width')->default(80);
            $table->string('receipt_footer', 120)->nullable();
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->timestamp('preparing_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedBigInteger('delivered_by')->nullable();
            $table->index(['restaurant_id', 'branch_id', 'status', 'preparation_status'], 'pos_orders_kitchen_index');
            foreach (['prepared_by', 'delivered_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->timestamp('served_at')->nullable();
            $table->unsignedBigInteger('served_by')->nullable();
            $table->foreign(['restaurant_id', 'served_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            $table->string('receipt_token', 43)->nullable()->unique();   // opaque, revocable; only set once a bill is paid
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::CHECKS as $table => $checks) {
                foreach ($checks as $name => $expression) {
                    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::CHECKS as $table => $checks) {
                foreach (array_keys($checks) as $name) {
                    DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
                }
            }
        }
        Schema::table('pos_bills', function (Blueprint $table) {
            $table->dropUnique(['receipt_token']);
            $table->dropColumn('receipt_token');
        });
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'served_by']);
            $table->dropColumn(['served_at', 'served_by']);
        });
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'prepared_by']);
            $table->dropForeign(['restaurant_id', 'delivered_by']);
            $table->dropIndex('pos_orders_kitchen_index');
            $table->dropColumn(['preparing_at', 'ready_at', 'prepared_by', 'delivered_at', 'delivered_by']);
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['kitchen_output', 'receipt_mode', 'receipt_width', 'receipt_footer']);
        });
        Schema::enableForeignKeyConstraints();
    }
};
