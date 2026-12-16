<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One permanent six-digit order number per restaurant; it replaces the visible bill number. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->string('order_ref', 6)->nullable();
        });

        $used = [];
        DB::table('pos_orders')->orderBy('id')->select('id', 'restaurant_id')->each(function ($order) use (&$used) {
            do {
                $ref = (string) random_int(100000, 999999);
            } while (isset($used[$order->restaurant_id][$ref]));
            $used[$order->restaurant_id][$ref] = true;
            DB::table('pos_orders')->where('id', $order->id)->update(['order_ref' => $ref]);
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'order_ref'], 'pos_orders_order_ref_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropUnique('pos_orders_order_ref_unique');
            $table->dropColumn('order_ref');
        });
    }
};
