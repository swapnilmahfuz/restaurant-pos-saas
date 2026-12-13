<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: persistent tables, table visits, guest QR requests, waiter assignment history. Additive only.
 * Every row carries restaurant and branch ownership through composite foreign keys.
 */
return new class extends Migration
{
    private const CHECKS = [
        'dining_tables' => ['dining_tables_type_check' => "type IN ('single','two_seater','four_seater','family')", 'dining_tables_capacity_check' => 'capacity BETWEEN 1 AND 99'],
        'table_visits' => ['table_visits_status_check' => "status IN ('open','closed')"],
        'guest_requests' => ['guest_requests_status_check' => "status IN ('pending','accepted','rejected')"],
        'guest_request_lines' => ['guest_request_lines_quantity_check' => 'quantity BETWEEN 1 AND 99'],
    ];

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('guest_ordering_enabled')->default(false);
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $this->branchOwner($table);
            $table->string('code', 20);
            $table->string('type', 12);
            $table->unsignedSmallInteger('capacity');
            $table->string('section', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('public_token', 43)->nullable()->unique();   // opaque; null when the QR is revoked
            $table->unsignedInteger('qr_version')->default(1);
            $table->timestamps();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->unique(['restaurant_id', 'branch_id', 'code']);
        });

        Schema::create('table_events', function (Blueprint $table) {
            $table->id();
            $this->tableOwner($table);
            $table->foreignId('staff_id')->nullable();
            $table->string('event', 32);
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['restaurant_id', 'branch_id', 'table_id', 'id']);
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('table_visits', function (Blueprint $table) {
            $table->id();
            $this->tableOwner($table);
            $table->string('status', 8);
            // equals table_id while the visit is open and NULL once closed: the unique key allows one open visit per table
            $table->unsignedBigInteger('active_table_id')->nullable()->unique();
            $table->foreignId('waiter_id')->nullable();
            $table->unsignedSmallInteger('guests')->nullable();
            $table->string('source', 8);
            $table->foreignId('opened_by');
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->index(['restaurant_id', 'branch_id', 'status']);
            foreach (['waiter_id', 'opened_by', 'closed_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::create('table_visit_waiters', function (Blueprint $table) {
            $table->id();
            $this->branchOwner($table);
            $table->foreignId('visit_id');
            $table->foreignId('waiter_id');
            $table->foreignId('assigned_by');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreign(['restaurant_id', 'branch_id', 'visit_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('table_visits')->restrictOnDelete();
            foreach (['waiter_id', 'assigned_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::create('guest_requests', function (Blueprint $table) {
            $table->id();
            $this->tableOwner($table);
            $table->uuid('request_key');
            $table->string('status', 8);
            $table->string('note', 250)->nullable();
            $table->timestamp('created_at');
            $table->foreignId('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 250)->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->unique(['restaurant_id', 'branch_id', 'request_key']);
            $table->unique(['restaurant_id', 'branch_id', 'id']);
            $table->index(['restaurant_id', 'branch_id', 'status', 'id']);
            foreach (['verified_by', 'decided_by'] as $column) {
                $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });

        Schema::create('guest_request_lines', function (Blueprint $table) {
            $table->id();
            $this->branchOwner($table);
            $table->foreignId('request_id');
            $table->foreignId('product_id');
            $table->string('product_name', 120);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedSmallInteger('quantity');
            $table->string('note', 120)->nullable();
            $table->foreign(['restaurant_id', 'branch_id', 'request_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('guest_requests')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'product_id'])->references(['restaurant_id', 'id'])->on('menu_products')->restrictOnDelete();
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('table_visit_id')->nullable()->unique();
            $table->foreign(['restaurant_id', 'branch_id', 'table_visit_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('table_visits')->restrictOnDelete();
        });
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('table_id')->nullable();
            $table->unsignedBigInteger('guest_request_id')->nullable()->unique();
            $table->foreign(['restaurant_id', 'branch_id', 'table_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('dining_tables')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::CHECKS as $table => $checks) {
                foreach ($checks as $name => $expression) {
                    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
                }
            }
        }
    }

    private function branchOwner(Blueprint $table): void
    {
        $table->foreignId('restaurant_id');
        $table->foreignId('branch_id');
        $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
    }

    private function tableOwner(Blueprint $table): void
    {
        $table->foreignId('restaurant_id');
        $table->foreignId('branch_id');
        $table->foreignId('table_id');
        $table->foreign(['restaurant_id', 'branch_id', 'table_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('dining_tables')->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'branch_id', 'table_id']);
            $table->dropUnique(['guest_request_id']);
            $table->dropColumn(['table_id', 'guest_request_id']);
        });
        Schema::table('pos_bills', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'branch_id', 'table_visit_id']);
            $table->dropUnique(['table_visit_id']);
            $table->dropColumn('table_visit_id');
        });
        foreach (['guest_request_lines', 'guest_requests', 'table_visit_waiters', 'table_visits', 'table_events', 'dining_tables'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('guest_ordering_enabled'));
        Schema::enableForeignKeyConstraints();
    }
};
