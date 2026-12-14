<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner decision D47: the receiving branch counts what arrived and the difference is written off as a transfer loss. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('loss_milli')->default(0);     // sent - received, kept so the loss is visible and valued
            $table->unsignedBigInteger('loss_minor')->default(0);     // loss valued at the cost when it was sent
        });
    }

    public function down(): void
    {
        Schema::table('transfer_lines', fn (Blueprint $table) => $table->dropColumn(['loss_milli', 'loss_minor']));
    }
};
