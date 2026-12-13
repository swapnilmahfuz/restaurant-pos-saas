<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 structure only: a registry of outside connections (payment gateway, messaging, attendance device, accounting
 * export, weather), each disabled until the owner enables it, with signed inbound events and a log. No provider is
 * chosen or called. Secrets are stored encrypted with the application key and shown once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('branch_id')->nullable();          // null = the whole restaurant
            $table->string('kind', 20);
            $table->string('provider', 60);
            $table->string('label', 80);
            $table->string('status', 8)->default('disabled');             // disabled | enabled
            $table->string('public_id', 32)->unique();
            $table->text('secret');                                       // encrypted
            $table->boolean('is_paid')->default(false);
            $table->unsignedBigInteger('monthly_cost_minor')->nullable();
            $table->foreignId('cost_approved_by')->nullable();
            $table->timestamp('cost_approved_at')->nullable();
            $table->foreignId('created_by');
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->index(['restaurant_id', 'kind']);
        });
        Schema::create('integration_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('integration_id');
            $table->string('event_id', 80);
            $table->string('outcome', 10);                                // accepted | rejected
            $table->string('reason', 120)->nullable();
            $table->char('payload_sha256', 64);
            $table->text('payload')->nullable();                          // accepted events only, up to 16 KB
            $table->timestamp('received_at');
            $table->foreign(['restaurant_id', 'integration_id'])->references(['restaurant_id', 'id'])->on('integrations')->restrictOnDelete();
            $table->unique(['integration_id', 'event_id']);               // replay protection
            $table->index(['restaurant_id', 'received_at']);
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE integrations ADD CONSTRAINT integrations_kind_chk CHECK (kind IN ('payment_gateway','messaging','attendance_device','accounting','weather'))");
            DB::statement("ALTER TABLE integrations ADD CONSTRAINT integrations_status_chk CHECK (status IN ('disabled','enabled'))");
            DB::statement("ALTER TABLE integration_events ADD CONSTRAINT integration_events_outcome_chk CHECK (outcome IN ('accepted','rejected'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_events');
        Schema::dropIfExists('integrations');
    }
};
