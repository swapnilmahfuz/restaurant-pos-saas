<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 4: expenses (with audited edits) and daily cash closings. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->date('expense_date');
            $table->string('category', 40);
            $table->string('description', 200);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('paid_minor');
            $table->string('reference', 120)->nullable();
            $table->string('status', 8)->default('active');         // active | voided (never deleted)
            $table->string('void_reason', 250)->nullable();
            $table->char('dedupe_hash', 64);                          // same branch, date, category, amount and description
            $table->uuid('request_key');
            $table->foreignId('created_by');
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'branch_id', 'dedupe_hash'], 'expenses_dedupe_unique');
            $table->unique(['restaurant_id', 'branch_id', 'request_key'], 'expenses_key_unique');
            $table->index(['restaurant_id', 'branch_id', 'expense_date']);
            foreach (['created_by', 'updated_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::create('expense_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('expense_id');
            $table->foreignId('staff_id');
            $table->string('event', 16);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 250)->nullable();
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->date('business_date');
            $table->string('status', 8)->default('draft');            // draft | closed
            $table->unsignedBigInteger('opening_float_minor')->default(0);
            $table->json('denominations');                             // {"1000": count, ...}
            $table->unsignedBigInteger('counted_minor')->default(0);
            $table->bigInteger('expected_minor')->nullable();          // fixed when the day is closed
            $table->bigInteger('variance_minor')->nullable();
            $table->json('checklist');
            $table->string('handover_to', 80)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('updated_by');
            $table->foreignId('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('reopened_count')->default(0);
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->unique(['restaurant_id', 'branch_id', 'business_date'], 'cash_closings_day_unique');
            foreach (['updated_by', 'closed_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_status_check CHECK (status IN ('active','voided'))");
            DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amounts_check CHECK (amount_minor > 0 AND paid_minor <= amount_minor)');
            DB::statement("ALTER TABLE cash_closings ADD CONSTRAINT cash_closings_status_check CHECK (status IN ('draft','closed'))");
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['cash_closings', 'expense_events', 'expenses'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::enableForeignKeyConstraints();
    }
};
