<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Floors, areas and a 2D plan per area. Additive only. A branch has floors; a floor has areas; every area has its own plan
 * (walls, doors, bar counters) and holds tables. Table codes stay unique inside the branch (existing key on dining_tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->string('name', 60);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'branch_id', 'name']);
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('floor_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('floor_id');
            $table->string('name', 60);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'branch_id', 'floor_id', 'name']);
            $table->foreign(['restaurant_id', 'branch_id', 'floor_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('floors')->restrictOnDelete();
        });

        Schema::create('plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('area_id');
            $table->string('kind', 8);   // wall, door, counter
            $table->string('label', 40)->nullable();
            $table->unsignedSmallInteger('x');
            $table->unsignedSmallInteger('y');
            $table->unsignedSmallInteger('w');
            $table->unsignedSmallInteger('h');
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'area_id']);
            $table->foreign(['restaurant_id', 'branch_id', 'area_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('floor_areas')->restrictOnDelete();
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable();
            $table->string('shape', 8)->default('square');   // square or round
            $table->unsignedSmallInteger('plan_x')->nullable();
            $table->unsignedSmallInteger('plan_y')->nullable();
            $table->unsignedSmallInteger('plan_w')->nullable();
            $table->unsignedSmallInteger('plan_h')->nullable();
            $table->foreign(['restaurant_id', 'branch_id', 'area_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('floor_areas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'branch_id', 'area_id']);
            $table->dropColumn(['area_id', 'shape', 'plan_x', 'plan_y', 'plan_w', 'plan_h']);
        });
        foreach (['plan_items', 'floor_areas', 'floors'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::enableForeignKeyConstraints();
    }
};
