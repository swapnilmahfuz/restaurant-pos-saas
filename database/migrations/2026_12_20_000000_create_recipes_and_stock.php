<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: ingredients, versioned recipes (with sub-recipes and branch versions) and an append-only stock ledger.
 * Quantities are integers in thousandths of the ingredient's base unit (g, ml or pc). Money is integer minor units per kg, l or pc.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('inventory_trigger', 10)->default('none');   // none preparing ready settled: owner decision D41 is open
        });

        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 80);
            $table->string('base_unit', 2);                       // g ml pc
            $table->unsignedBigInteger('cost_minor')->default(0);   // per kg, per l or per pc
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 120);
            $table->string('kind', 4);                            // dish prep
            $table->unsignedBigInteger('product_id')->nullable();   // dishes: the menu product sold
            $table->string('yield_unit', 7);                      // portion for dishes; g ml pc for prep items
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'product_id'])->references(['restaurant_id', 'id'])->on('menu_products')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'product_id']);
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('recipe_id');
            $table->unsignedBigInteger('branch_id')->nullable();     // null: all branches
            $table->unsignedInteger('version_no');
            $table->string('status', 8);                          // draft pending approved rejected retired
            $table->unsignedBigInteger('yield_milli');            // portions (dish) or output quantity (prep), thousandths
            $table->unsignedSmallInteger('waste_bp')->default(0);   // extra quantity for waste, in basis points
            $table->string('note', 250)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'recipe_id'])->references(['restaurant_id', 'id'])->on('recipes')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'created_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'decided_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['recipe_id', 'version_no']);
            $table->index(['restaurant_id', 'recipe_id', 'status']);
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('version_id');
            $table->unsignedBigInteger('ingredient_id')->nullable();
            $table->unsignedBigInteger('sub_recipe_id')->nullable();
            $table->unsignedBigInteger('quantity_milli');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'version_id'])->references(['restaurant_id', 'id'])->on('recipe_versions')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'sub_recipe_id'])->references(['restaurant_id', 'id'])->on('recipes')->restrictOnDelete();
            $table->unique(['version_id', 'ingredient_id']);
            $table->unique(['version_id', 'sub_recipe_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->string('kind', 11);                           // receipt waste correction consumption reversal
            $table->bigInteger('quantity_milli');                 // signed; stock on hand is the sum
            $table->unsignedBigInteger('unit_cost_minor')->default(0);   // cost per kg/l/pc when posted
            $table->string('reason', 250)->nullable();
            $table->string('reference', 120)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('recipe_version_id')->nullable();
            $table->string('request_key', 36)->nullable();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'ingredient_id'])->references(['restaurant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'order_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('pos_orders')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'recipe_version_id'])->references(['restaurant_id', 'id'])->on('recipe_versions')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'order_id', 'ingredient_id', 'kind'], 'stock_once_per_order');
            $table->unique(['restaurant_id', 'branch_id', 'request_key'], 'stock_request_once');
            $table->index(['restaurant_id', 'branch_id', 'ingredient_id']);
            $table->index(['restaurant_id', 'branch_id', 'created_at']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_inventory_trigger_check CHECK (inventory_trigger IN ('none','preparing','ready','settled'))");
            DB::statement("ALTER TABLE ingredients ADD CONSTRAINT ingredients_unit_check CHECK (base_unit IN ('g','ml','pc'))");
            DB::statement("ALTER TABLE recipes ADD CONSTRAINT recipes_kind_check CHECK ((kind = 'dish' AND yield_unit = 'portion') OR (kind = 'prep' AND yield_unit IN ('g','ml','pc')))");
            DB::statement("ALTER TABLE recipe_versions ADD CONSTRAINT recipe_versions_status_check CHECK (status IN ('draft','pending','approved','rejected','retired') AND yield_milli > 0)");
            DB::statement('ALTER TABLE recipe_lines ADD CONSTRAINT recipe_lines_one_source_check CHECK ((ingredient_id IS NULL) <> (sub_recipe_id IS NULL) AND quantity_milli > 0)');
            DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_kind_check CHECK (kind IN ('receipt','waste','correction','consumption','reversal'))");
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['stock_movements', 'recipe_lines', 'recipe_versions', 'recipes', 'ingredients'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('inventory_trigger'));
        Schema::enableForeignKeyConstraints();
    }
};
