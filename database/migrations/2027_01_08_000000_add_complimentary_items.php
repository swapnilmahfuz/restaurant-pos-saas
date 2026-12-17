<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Complimentary (free) units on an order line. The line keeps its full ordered quantity for the kitchen, stock and delivery;
 * comp_quantity of those units are free. Older lines get zero. The private reason lives in its own table and is only ever
 * shown to the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->unsignedInteger('comp_quantity')->default(0);
        });
        Schema::create('pos_line_complimentary', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('order_line_id');
            $table->unsignedInteger('quantity');
            $table->string('reason', 300);
            $table->foreignId('staff_id');
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'branch_id', 'order_line_id'], 'line_comp_once');
            $table->foreign(['restaurant_id', 'branch_id', 'order_line_id'], 'line_comp_line_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('pos_order_lines')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE pos_order_lines ADD CONSTRAINT order_lines_comp_chk CHECK (comp_quantity <= quantity)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_line_complimentary');
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE pos_order_lines DROP CONSTRAINT order_lines_comp_chk');
        }
        Schema::table('pos_order_lines', fn (Blueprint $table) => $table->dropColumn('comp_quantity'));
    }
};
