<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A menu item the owner deleted after it was sold leaves the menu but keeps its row, so old bills and reports still name it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_products', fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('menu_products', fn (Blueprint $table) => $table->dropColumn('deleted_at'));
    }
};
