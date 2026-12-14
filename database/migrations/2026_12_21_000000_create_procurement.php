<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: suppliers, requisitions, purchase orders, receipts that double as payable records, supplier payments, demand
 * adjustments for forecasting and branch-to-branch stock transfers. Additive only.
 */
return new class extends Migration
{
    private function staffKey(Blueprint $table, string $column): void
    {
        $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 80);
            $table->string('phone', 25)->nullable();
            $table->string('notes', 250)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::create('supplier_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedSmallInteger('lead_days')->default(1);
            $table->unsignedBigInteger('pack_milli')->default(1000);        // package size, thousandths of the base unit
            $table->unsignedInteger('min_packs')->default(1);
            $table->unsignedBigInteger('price_minor')->default(0);          // per kg, l or pc
            $table->unsignedBigInteger('preferred_for')->nullable();        // = ingredient_id when this is the preferred supplier
            $table->timestamps();
            $table->foreign(['restaurant_id', 'supplier_id'])->references(['restaurant_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->unique(['supplier_id', 'ingredient_id']);
            $table->unique(['restaurant_id', 'preferred_for'], 'supplier_items_one_preferred');
        });

        Schema::create('branch_ingredient_settings', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('safety_milli')->default(0);
            $table->timestamps();
            $table->primary(['branch_id', 'ingredient_id']);
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('demand_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->string('kind', 9);                  // promotion season weather event
            $table->string('label', 80);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('factor_bp');   // 10000 = no change, 12000 = 20% more demand
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $table->index(['restaurant_id', 'branch_id', 'starts_on']);
        });

        Schema::create('requisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->string('status', 9);                // draft submitted approved rejected cancelled
            $table->string('note', 250)->nullable();
            $table->foreignId('created_by');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $this->staffKey($table, 'decided_by');
            $table->unique(['restaurant_id', 'branch_id', 'id']);
        });

        Schema::create('requisition_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('requisition_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id', 'requisition_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('requisitions')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'supplier_id'])->references(['restaurant_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->unique(['requisition_id', 'ingredient_id']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('requisition_id')->nullable();
            $table->string('number', 20);
            $table->string('status', 9);                // draft ordered partial received cancelled
            $table->date('expected_on')->nullable();
            $table->string('note', 250)->nullable();
            $table->foreignId('created_by');
            $table->unsignedBigInteger('ordered_by')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'supplier_id'])->references(['restaurant_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'requisition_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('requisitions')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $this->staffKey($table, 'ordered_by');
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'number']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('ordered_milli');
            $table->unsignedBigInteger('received_milli')->default(0);
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id', 'purchase_order_id'], 'po_lines_po_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->unique(['purchase_order_id', 'ingredient_id']);
            $table->unique(['restaurant_id', 'branch_id', 'id'], 'po_lines_branch_unique');
        });

        // a receipt is also the payable: what the branch owes the supplier for the goods that arrived
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('invoice_ref', 120)->nullable();
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('expense_id')->nullable()->unique();   // the one expense this receipt created
            $table->uuid('request_key');
            $table->foreignId('received_by');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'purchase_order_id'], 'receipts_po_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'supplier_id'])->references(['restaurant_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'], 'receipts_expense_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
            $this->staffKey($table, 'received_by');
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'branch_id', 'request_key'], 'receipts_key_unique');
        });

        Schema::create('purchase_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('receipt_id');
            $table->unsignedBigInteger('po_line_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('price_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->unsignedBigInteger('movement_id')->unique();
            $table->foreign(['restaurant_id', 'branch_id', 'receipt_id'], 'receipt_lines_receipt_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_receipts')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'po_line_id'], 'receipt_lines_po_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign('movement_id')->references('id')->on('stock_movements')->restrictOnDelete();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('receipt_id');
            $table->unsignedBigInteger('amount_minor');
            $table->string('method', 8);
            $table->string('reference', 120)->nullable();
            $table->uuid('request_key');
            $table->foreignId('paid_by');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'receipt_id'], 'supplier_payments_receipt_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('purchase_receipts')->restrictOnDelete();
            $this->staffKey($table, 'paid_by');
            $table->unique(['restaurant_id', 'branch_id', 'request_key'], 'supplier_payments_key_unique');
        });

        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('from_branch_id');
            $table->unsignedBigInteger('to_branch_id');
            $table->string('status', 9);                // sent received cancelled
            $table->string('note', 250)->nullable();
            $table->foreignId('created_by');
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'from_branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'to_branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $this->staffKey($table, 'received_by');
            $table->unique(['restaurant_id', 'id']);
        });

        Schema::create('transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('transfer_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('sent_milli');
            $table->unsignedBigInteger('received_milli')->nullable();
            $table->unsignedBigInteger('out_movement_id')->nullable();
            $table->unsignedBigInteger('in_movement_id')->nullable();
            $table->foreign(['restaurant_id', 'transfer_id'])->references(['restaurant_id', 'id'])->on('transfers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->unique(['transfer_id', 'ingredient_id']);
        });

        Schema::table('stock_movements', fn (Blueprint $table) => $table->string('kind', 14)->change());

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_kind_check');
            DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_kind_check CHECK (kind IN ('receipt','waste','correction','consumption','reversal','transfer_out','transfer_in'))");
            DB::statement("ALTER TABLE requisitions ADD CONSTRAINT requisitions_status_check CHECK (status IN ('draft','submitted','approved','rejected','cancelled'))");
            DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status_check CHECK (status IN ('draft','ordered','partial','received','cancelled'))");
            DB::statement("ALTER TABLE transfers ADD CONSTRAINT transfers_status_check CHECK (status IN ('sent','received','cancelled') AND from_branch_id <> to_branch_id)");
            DB::statement("ALTER TABLE demand_events ADD CONSTRAINT demand_events_check CHECK (kind IN ('promotion','season','weather','event') AND ends_on >= starts_on AND factor_bp BETWEEN 1000 AND 30000)");
            DB::statement('ALTER TABLE purchase_order_lines ADD CONSTRAINT po_lines_qty_check CHECK (ordered_milli > 0 AND received_milli <= ordered_milli)');
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['transfer_lines', 'transfers', 'supplier_payments', 'purchase_receipt_lines', 'purchase_receipts', 'purchase_order_lines', 'purchase_orders', 'requisition_lines', 'requisitions', 'demand_events', 'branch_ingredient_settings', 'supplier_items', 'suppliers'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::enableForeignKeyConstraints();
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_kind_check');
            DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_kind_check CHECK (kind IN ('receipt','waste','correction','consumption','reversal'))");
        }
    }
};
