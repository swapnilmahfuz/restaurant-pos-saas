<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Item-by-item Ready on the Active Orders board: per-line ready time and person, an order version for stale-screen checks, and request ids. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->timestamp('ready_at')->nullable();
            $table->unsignedBigInteger('ready_by')->nullable();
            $table->foreign(['restaurant_id', 'ready_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unsignedInteger('kitchen_version')->default(0);
        });

        Schema::create('kitchen_ops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('order_id');
            $table->char('op', 36);
            $table->string('action', 16);
            $table->unsignedBigInteger('line_id')->nullable();
            $table->unsignedBigInteger('staff_id');
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'op'], 'kitchen_op_once');
            $table->foreign(['restaurant_id', 'branch_id', 'order_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('pos_orders')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_ops');
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn('kitchen_version'));
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'ready_by']);
            $table->dropColumn(['ready_at', 'ready_by']);
        });
    }
};
