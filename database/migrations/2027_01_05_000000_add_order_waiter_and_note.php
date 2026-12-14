<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The waiter chosen in the order window and a note for the whole order (shown to the kitchen). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('waiter_id')->nullable();
            $table->string('note', 250)->nullable();
            $table->foreign(['restaurant_id', 'waiter_id'], 'pos_orders_waiter_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropForeign('pos_orders_waiter_fk');
            $table->dropColumn(['waiter_id', 'note']);
        });
    }
};
