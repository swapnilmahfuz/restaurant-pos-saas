<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: employee profiles (independent of POS logins), branch assignments, shifts, roster, holidays, manual attendance and
 * leave, salary advances with multi-month recovery, and payroll runs (preview, approval, finalisation, payment, corrections).
 * Payroll policy values are chosen by the owner and left empty until then (D49).
 */
return new class extends Migration
{
    private function staffKey(Blueprint $table, string $column): void
    {
        $table->foreign(['restaurant_id', $column])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('payroll_policies', function (Blueprint $table) {
            $table->unsignedBigInteger('restaurant_id')->primary();
            $table->unsignedSmallInteger('divisor_days')->nullable();         // monthly salary / this = one day's pay; owner decides
            $table->boolean('absence_deducts')->nullable();
            $table->boolean('unpaid_leave_deducts')->nullable();
            $table->string('proration', 8)->nullable();                         // none | calendar (joining and leaving month)
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 80);
            $table->string('phone', 25)->nullable();
            $table->string('designation', 60)->nullable();
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->unsignedBigInteger('salary_minor');                         // monthly
            $table->unsignedBigInteger('staff_id')->nullable()->unique();      // optional link to a POS login; HR works without one
            $table->unsignedBigInteger('primary_branch_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'primary_branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $this->staffKey($table, 'staff_id');
            $table->unique(['restaurant_id', 'id']);
        });

        Schema::create('employee_branches', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('branch_id');
            $table->primary(['employee_id', 'branch_id']);
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 40);
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::create('roster_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->unsignedBigInteger('shift_id')->nullable();       // null with is_off = weekly off
            $table->boolean('is_off')->default(false);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'shift_id'])->references(['restaurant_id', 'id'])->on('shifts')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $table->unique(['employee_id', 'work_date']);
            $table->index(['restaurant_id', 'branch_id', 'work_date']);
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->date('holiday_on');
            $table->string('name', 80);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->unique(['restaurant_id', 'holiday_on']);
        });

        Schema::create('attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('status', 8);                         // present absent half
            $table->string('check_in', 5)->nullable();
            $table->string('check_out', 5)->nullable();
            $table->string('note', 200)->nullable();
            $table->unsignedBigInteger('recorded_by');
            $table->timestamps();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $this->staffKey($table, 'recorded_by');
            $table->unique(['employee_id', 'work_date']);
        });

        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->json('before')->nullable();
            $table->json('after');
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('staff_id');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $this->staffKey($table, 'staff_id');
        });

        Schema::create('leaves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('employee_id');
            $table->date('from_on');
            $table->date('to_on');
            $table->string('kind', 6);                           // paid unpaid
            $table->string('status', 9);                         // requested approved rejected cancelled
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $this->staffKey($table, 'decided_by');
            $table->index(['restaurant_id', 'employee_id', 'from_on']);
        });

        Schema::create('employee_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedSmallInteger('months');               // recovery over this many monthly payrolls
            $table->unsignedBigInteger('recovered_minor')->default(0);
            $table->string('method', 8);
            $table->string('reference', 120)->nullable();
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('expense_id')->unique();    // the one expense recorded when the cash was given
            $table->uuid('request_key');
            $table->unsignedBigInteger('given_by');
            $table->timestamp('given_at');
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'], 'advances_expense_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
            $this->staffKey($table, 'given_by');
            $table->unique(['restaurant_id', 'request_key'], 'employee_advances_key');
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->char('month', 7);                            // YYYY-MM
            $table->string('status', 9);                         // preview approved finalized
            $table->json('policy');                              // the owner's policy at preview time
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('finalized_by')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $this->staffKey($table, 'created_by');
            $this->staffKey($table, 'approved_by');
            $this->staffKey($table, 'finalized_by');
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'month']);
        });

        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('deduction_minor')->default(0);
            $table->unsignedBigInteger('recovery_minor')->default(0);
            $table->bigInteger('adjustment_minor')->default(0);        // audited corrections after finalisation
            $table->bigInteger('net_minor');
            $table->json('details');
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->string('payment', 6)->default('unpaid');            // unpaid paid
            $table->string('method', 8)->nullable();
            $table->string('reference', 120)->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'run_id'])->references(['restaurant_id', 'id'])->on('payroll_runs')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'employee_id'])->references(['restaurant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->restrictOnDelete();
            $this->staffKey($table, 'paid_by');
            $table->unique(['run_id', 'employee_id']);
            $table->unique(['restaurant_id', 'id']);
        });

        Schema::create('payroll_expenses', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('expense_id')->unique();
            $table->primary(['run_id', 'branch_id']);
            $table->foreign(['restaurant_id', 'run_id'])->references(['restaurant_id', 'id'])->on('payroll_runs')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'expense_id'], 'payroll_expenses_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('expenses')->restrictOnDelete();
        });

        Schema::create('payroll_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->unsignedBigInteger('line_id');
            $table->bigInteger('amount_minor');
            $table->string('reason', 250);
            $table->unsignedBigInteger('staff_id');
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'line_id'])->references(['restaurant_id', 'id'])->on('payroll_lines')->restrictOnDelete();
            $this->staffKey($table, 'staff_id');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE attendance ADD CONSTRAINT attendance_status_check CHECK (status IN ('present','absent','half'))");
            DB::statement("ALTER TABLE leaves ADD CONSTRAINT leaves_check CHECK (kind IN ('paid','unpaid') AND status IN ('requested','approved','rejected','cancelled') AND to_on >= from_on)");
            DB::statement("ALTER TABLE payroll_runs ADD CONSTRAINT payroll_runs_status_check CHECK (status IN ('preview','approved','finalized'))");
            DB::statement("ALTER TABLE payroll_policies ADD CONSTRAINT payroll_policies_check CHECK ((divisor_days IS NULL OR divisor_days BETWEEN 20 AND 31) AND (proration IS NULL OR proration IN ('none','calendar')))");
            DB::statement('ALTER TABLE employee_advances ADD CONSTRAINT advances_recovery_check CHECK (amount_minor > 0 AND months BETWEEN 1 AND 36 AND recovered_minor <= amount_minor)');
            DB::statement("ALTER TABLE payroll_lines ADD CONSTRAINT payroll_lines_payment_check CHECK (payment IN ('unpaid','paid'))");
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['payroll_adjustments', 'payroll_expenses', 'payroll_lines', 'payroll_runs', 'employee_advances', 'leaves', 'attendance_events', 'attendance', 'holidays', 'roster_entries', 'shifts', 'employee_branches', 'employees', 'payroll_policies'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::enableForeignKeyConstraints();
    }
};
