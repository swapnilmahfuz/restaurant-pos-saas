<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which supplier supplies an ingredient on which days of the month (for example days 1 to 25 supplier A, 26 to 31 supplier B).
 * branch_id empty means the rule is for the whole restaurant; a rule for a branch wins over it. The supplier must already
 * list the ingredient (that row carries the price and lead time), which the composite foreign key guarantees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_items', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'supplier_id', 'ingredient_id'], 'supplier_items_restaurant_supplier_ingredient');
        });

        Schema::create('supplier_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedTinyInteger('day_from');
            $table->unsignedTinyInteger('day_to');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'supplier_id', 'ingredient_id'], 'supplier_ranges_item_fk')->references(['restaurant_id', 'supplier_id', 'ingredient_id'])->on('supplier_items')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'created_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['restaurant_id', 'ingredient_id', 'branch_id'], 'supplier_ranges_lookup');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE supplier_ranges ADD CONSTRAINT supplier_ranges_days_check CHECK (day_from BETWEEN 1 AND 31 AND day_to BETWEEN 1 AND 31 AND day_from <= day_to)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ranges');
        Schema::table('supplier_items', fn (Blueprint $table) => $table->dropUnique('supplier_items_restaurant_supplier_ingredient'));
    }
};
