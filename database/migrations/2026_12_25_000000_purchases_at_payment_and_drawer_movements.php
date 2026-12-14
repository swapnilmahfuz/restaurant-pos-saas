<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner decisions D46 and D26. A supplier purchase is now an expense when the supplier is paid (each payment makes its own
 * expense); and cash paid out of the till for expenses reduces the cash expected at closing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('pay_method', 12)->nullable();     // how the paid part left the business; cash = from the till
        });
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('expense_id')->nullable()->unique();   // the expense this payment created (none for older receipts)
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'], 'supplier_payments_expense_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
        });
        Schema::create('drawer_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('expense_id');
            $table->string('direction', 3);                   // out = cash left the till, in = it came back (a void or a lower paid amount)
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('staff_id');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'], 'drawer_expense_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'], 'drawer_staff_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['restaurant_id', 'branch_id', 'created_at'], 'drawer_time_index');
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE drawer_movements ADD CONSTRAINT drawer_direction_chk CHECK (direction IN ('out','in') AND amount_minor > 0)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('drawer_movements');
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropForeign('supplier_payments_expense_fk');
            $table->dropUnique(['expense_id']);
            $table->dropColumn('expense_id');
        });
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('pay_method'));
    }
};
