<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chef ordering ("indent"): what a branch kitchen asks the Supply Chain Manager to buy for a date, one line per ingredient and date.
 * A line is locked once it is in a purchase order. The log is what the Supply Chain Manager is told about (new, changed, removed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->string('category', 30)->nullable();
        });

        Schema::create('chef_demand_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->date('needed_on');
            $table->unsignedBigInteger('quantity_milli');
            $table->string('remarks', 160)->nullable();
            $table->string('status', 9)->default('submitted');        // submitted seen in_po
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by');
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'purchase_order_id'], 'chef_lines_po_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'created_by'], 'chef_lines_created_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'updated_by'], 'chef_lines_updated_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'needed_on', 'ingredient_id'], 'chef_lines_one_per_day');
        });

        Schema::create('chef_demand_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->date('needed_on');
            $table->string('action', 8);                              // created changed removed
            $table->unsignedBigInteger('from_milli')->nullable();
            $table->unsignedBigInteger('to_milli')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'], 'chef_log_ingredient_fk')->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'created_by'], 'chef_log_created_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'acknowledged_by'], 'chef_log_ack_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['restaurant_id', 'branch_id', 'acknowledged_at'], 'chef_log_open');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE chef_demand_lines ADD CONSTRAINT chef_lines_status_check CHECK (status IN ('submitted','seen','in_po') AND quantity_milli > 0 AND ((status = 'in_po') = (purchase_order_id IS NOT NULL)))");
            DB::statement("ALTER TABLE chef_demand_log ADD CONSTRAINT chef_log_action_check CHECK (action IN ('created','changed','removed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chef_demand_log');
        Schema::dropIfExists('chef_demand_lines');
        Schema::table('ingredients', fn (Blueprint $table) => $table->dropColumn('category'));
    }
};
