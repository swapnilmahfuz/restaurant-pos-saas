<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner-added expense categories and a version number on expenses (stale-edit check). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('name', 40);
            $table->foreignId('created_by');
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
            $table->foreign(['restaurant_id', 'created_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('version');
        });
        Schema::dropIfExists('expense_categories');
    }
};
