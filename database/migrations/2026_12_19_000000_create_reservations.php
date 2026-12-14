<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: reservations, advances and their ledger. Additive only. Reservation times are Asia/Dhaka wall-clock times kept as
 * plain datetimes (no time-zone conversion), so overlap checks compare like with like.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->unsignedSmallInteger('reservation_minutes')->default(90);
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->string('name', 80);
            $table->string('phone', 20)->nullable();
            $table->unsignedSmallInteger('party_size');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedBigInteger('table_id');
            $table->string('notes', 250)->nullable();
            $table->string('status', 10);               // pending confirmed arrived seated completed cancelled no_show
            $table->string('status_reason', 250)->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('table_visit_id')->nullable()->unique();
            $table->foreignId('created_by');
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'table_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('dining_tables')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'table_visit_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('table_visits')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'customer_id'])->references(['restaurant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'created_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->index(['restaurant_id', 'branch_id', 'table_id', 'starts_at'], 'reservations_slot_index');
            $table->index(['restaurant_id', 'branch_id', 'starts_at']);
        });

        Schema::create('reservation_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('reservation_id')->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->string('method', 8);
            $table->string('reference', 120)->nullable();
            $table->unsignedBigInteger('applied_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->unsignedBigInteger('forfeited_minor')->default(0);
            $table->unsignedBigInteger('applied_bill_id')->nullable();
            $table->foreignId('received_by');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id', 'reservation_id'], 'advances_reservation_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('reservations')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'received_by'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('reservation_advance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('reservation_id');
            $table->string('event', 10);                // received applied refunded forfeited
            $table->unsignedBigInteger('amount_minor');
            $table->string('method', 8)->nullable();
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->string('reason', 250)->nullable();
            $table->foreignId('staff_id');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'reservation_id'], 'advance_events_reservation_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('reservations')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['restaurant_id', 'branch_id', 'created_at'], 'advance_events_day_index');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending','confirmed','arrived','seated','completed','cancelled','no_show'))");
            DB::statement('ALTER TABLE reservations ADD CONSTRAINT reservations_window_check CHECK (ends_at > starts_at AND party_size BETWEEN 1 AND 500)');
            DB::statement('ALTER TABLE reservation_advances ADD CONSTRAINT advances_ledger_check CHECK (amount_minor > 0 AND applied_minor + refunded_minor + forfeited_minor <= amount_minor)');
            DB::statement("ALTER TABLE reservation_advances ADD CONSTRAINT advances_method_check CHECK (method IN ('cash','bkash','nagad','card','other'))");
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['reservation_advance_events', 'reservation_advances', 'reservations'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('reservation_minutes'));
        Schema::enableForeignKeyConstraints();
    }
};
