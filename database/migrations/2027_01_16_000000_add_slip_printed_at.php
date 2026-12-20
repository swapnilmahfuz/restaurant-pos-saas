<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The first print of a receipt or kitchen token is the original; any later print is marked DUPLICATE. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_bills', fn (Blueprint $table) => $table->timestamp('receipt_printed_at')->nullable());
        Schema::table('pos_orders', fn (Blueprint $table) => $table->timestamp('ticket_printed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('pos_bills', fn (Blueprint $table) => $table->dropColumn('receipt_printed_at'));
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn('ticket_printed_at'));
    }
};
