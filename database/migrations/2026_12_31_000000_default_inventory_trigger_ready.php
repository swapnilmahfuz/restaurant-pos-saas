<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D41: stock is posted when the kitchen marks a dish ready. New branches start there; existing branches keep their own choice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->string('inventory_trigger', 10)->default('ready')->change());
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->string('inventory_trigger', 10)->default('none')->change());
    }
};
