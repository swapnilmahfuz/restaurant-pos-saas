<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Home delivery: a public order page per branch, platform-wide customer accounts, opening hours and delivery requests that
 * staff accept (they then become normal Pay Later orders). Additive only. The platform module "delivery" starts switched off
 * for every restaurant and branch; the central administrator grants it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('erp_modules')->where('code', 'delivery')->exists()) {
            DB::table('erp_modules')->insert(['code' => 'delivery', 'name' => 'Home delivery', 'tier' => 'advanced']);
        }

        Schema::create('shop_customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('phone', 20)->unique();
            $table->string('email', 120)->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->index('email');
        });

        Schema::create('shop_customer_resets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_customer_id')->constrained('shop_customers')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('delivery_slug', 80)->nullable()->unique();
            $table->boolean('delivery_switch')->default(false);
            $table->unsignedBigInteger('delivery_charge_minor')->default(0);
        });

        Schema::table('menu_products', function (Blueprint $table) {
            $table->boolean('is_system')->default(false);
        });

        Schema::create('branch_hours', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->unsignedTinyInteger('weekday');   // 0 = Sunday ... 6 = Saturday
            $table->boolean('is_open')->default(true);
            $table->string('opens_at', 5);
            $table->string('closes_at', 5);
            $table->primary(['restaurant_id', 'branch_id', 'weekday']);
            $table->foreign(['restaurant_id', 'branch_id'], 'branch_hours_branch_fk')->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('delivery_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('shop_customer_id')->constrained('shop_customers')->restrictOnDelete();
            $table->uuid('request_key');
            $table->string('status', 10);   // pending, accepted, declined
            $table->string('name', 80);
            $table->string('phone', 20);
            $table->string('address', 250);
            $table->string('note', 250)->nullable();
            $table->unsignedBigInteger('delivery_charge_minor')->default(0);
            $table->string('ip_hash', 64);
            $table->foreignId('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 250)->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            $table->unsignedBigInteger('bill_id')->nullable()->unique();
            $table->foreignId('released_by')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('rider_name', 80)->nullable();
            $table->string('rider_phone', 20)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['shop_customer_id', 'request_key']);
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->index(['restaurant_id', 'branch_id', 'status', 'id']);
            $table->index(['shop_customer_id', 'id']);
            $table->index(['ip_hash', 'status']);
            $table->foreign(['restaurant_id', 'branch_id'], 'dl_requests_branch_fk')->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            foreach (['decided_by', 'released_by'] as $column) {
                $table->foreign(['restaurant_id', $column], 'dl_requests_'.$column.'_fk')->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::create('delivery_request_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('request_id');
            $table->foreignId('product_id');
            $table->string('product_name', 120);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedSmallInteger('quantity');
            $table->string('note', 120)->nullable();
            $table->foreign(['restaurant_id', 'branch_id', 'request_id'], 'dl_lines_request_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('delivery_requests')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'product_id'], 'dl_lines_product_fk')->references(['restaurant_id', 'id'])->on('menu_products')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_request_lines');
        Schema::dropIfExists('delivery_requests');
        Schema::dropIfExists('branch_hours');
        Schema::table('menu_products', fn (Blueprint $table) => $table->dropColumn('is_system'));
        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique(['delivery_slug']);
            $table->dropColumn(['delivery_slug', 'delivery_switch', 'delivery_charge_minor']);
        });
        Schema::dropIfExists('shop_customer_resets');
        Schema::dropIfExists('shop_customers');
        DB::table('erp_modules')->where('code', 'delivery')->delete();
    }
};
