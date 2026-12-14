<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order types (dine in, takeaway, delivery with a channel), rounding of the bill total to the nearest taka, food item photos,
 * and the receipt layout (restaurant logo, header and footer text).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_bills', function (Blueprint $table) {
            $table->string('order_type', 10)->default('dine_in');
            $table->string('delivery_channel', 30)->nullable();
            $table->string('delivery_phone', 25)->nullable();
            $table->string('delivery_address', 250)->nullable();
        });
        Schema::table('pos_orders', fn (Blueprint $table) => $table->integer('rounding_minor')->default(0));
        Schema::table('menu_products', fn (Blueprint $table) => $table->string('photo_path', 120)->nullable());
        Schema::table('restaurants', fn (Blueprint $table) => $table->string('logo_path', 120)->nullable());
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('round_to_taka')->default(false);
            $table->boolean('receipt_show_logo')->default(false);
            $table->string('receipt_header', 120)->nullable();
        });
        // The owner decided that bill totals round to the nearest taka. Existing branches switch it on (it only affects new orders);
        // branches created from now on get it from the code that creates them, and the owner can turn it off per branch.
        DB::table('branches')->update(['round_to_taka' => true]);
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['round_to_taka', 'receipt_show_logo', 'receipt_header']));
        Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn('logo_path'));
        Schema::table('menu_products', fn (Blueprint $table) => $table->dropColumn('photo_path'));
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn('rounding_minor'));
        Schema::table('pos_bills', fn (Blueprint $table) => $table->dropColumn(['order_type', 'delivery_channel', 'delivery_phone', 'delivery_address']));
    }
};
