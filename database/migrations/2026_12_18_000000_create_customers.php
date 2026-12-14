<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 5: optional customer capture and restaurant-wide CRM. Additive only. Marketing consent is its own audited field. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 80)->nullable();
            $table->string('phone', 20)->nullable();
            $table->boolean('marketing_consent')->default(false);
            $table->timestamp('consent_updated_at')->nullable();
            $table->timestamp('anonymized_at')->nullable();
            $table->unsignedBigInteger('first_branch_id')->nullable();
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'first_branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'phone'], 'customers_phone_unique');
        });

        Schema::create('customer_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('customer_id');
            $table->boolean('consent');
            $table->string('source', 8);                 // counter | guest | table | staff
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'customer_id'])->references(['restaurant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['restaurant_id', 'customer_id']);
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreign(['restaurant_id', 'customer_id'])->references(['restaurant_id', 'id'])->on('customers')->restrictOnDelete();
        });
        Schema::table('table_visits', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreign(['restaurant_id', 'customer_id'])->references(['restaurant_id', 'id'])->on('customers')->restrictOnDelete();
        });
        Schema::table('guest_requests', function (Blueprint $table) {
            // kept only while the request waits; cleared when staff decide
            $table->string('customer_name', 80)->nullable();
            $table->string('customer_phone', 20)->nullable();
            $table->boolean('marketing_consent')->default(false);
        });
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::table('guest_requests', fn (Blueprint $table) => $table->dropColumn(['customer_name', 'customer_phone', 'marketing_consent']));
        foreach (['table_visits', 'pos_bills'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['restaurant_id', 'customer_id']);
                $table->dropColumn('customer_id');
            });
        }
        Schema::dropIfExists('customer_consents');
        Schema::dropIfExists('customers');
        Schema::enableForeignKeyConstraints();
    }
};
