<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR section: fuller employee profile (ID code, picture, parents, address, NID, blood group), the owner's holiday, leave and
 * salary-day rules, the separate salary password and its lock settings, a leave type, and holiday encashment on payroll lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('code', 20)->nullable();
            $table->string('photo_path', 120)->nullable();
            $table->string('father_name', 80)->nullable();
            $table->string('mother_name', 80)->nullable();
            $table->string('address', 250)->nullable();
            $table->string('nid', 20)->nullable();
            $table->string('blood_group', 3)->nullable();
            $table->unique(['restaurant_id', 'code'], 'employees_code_unique');
            $table->unique(['restaurant_id', 'nid'], 'employees_nid_unique');
        });

        // Existing employees get an ID code now: three letters of the restaurant, then a number.
        foreach (DB::table('restaurants')->get(['id', 'name']) as $restaurant) {
            $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $restaurant->name).'XXX', 0, 3));
            foreach (DB::table('employees')->where('restaurant_id', $restaurant->id)->orderBy('id')->pluck('id')->values() as $i => $id) {
                DB::table('employees')->where('id', $id)->update(['code' => $prefix.'-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT)]);
            }
        }

        Schema::table('payroll_policies', function (Blueprint $table) {
            $table->string('day_basis', 14)->default('days30');                    // days30 | less_holidays
            $table->unsignedTinyInteger('monthly_holidays')->default(4);
            $table->boolean('encash_holidays')->default(false);
            $table->unsignedTinyInteger('weekly_off')->default(5);                 // 0 Sunday .. 6 Saturday
            $table->string('open_from', 5)->default('10:00');
            $table->string('open_to', 5)->default('23:00');
            $table->unsignedSmallInteger('casual_days')->default(10);
            $table->unsignedSmallInteger('sick_days')->default(14);
            $table->unsignedSmallInteger('earned_days')->default(12);
            $table->unsignedSmallInteger('special_days')->default(5);
            $table->string('special_name', 40)->default('Special leave');
            $table->boolean('special_paid')->default(true);
            $table->string('salary_lock_hash')->nullable();
            $table->unsignedTinyInteger('salary_lock_minutes')->default(5);
            $table->boolean('manager_sees_salary')->default(true);
            $table->unsignedTinyInteger('lock_failures')->default(0);
            $table->timestamp('lock_blocked_until')->nullable();
        });

        Schema::table('leaves', function (Blueprint $table) {
            $table->string('type', 8)->default('casual');                          // casual sick earned special holiday
        });

        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('encashment_minor')->default(0);
        });

        DB::table('erp_modules')->where('code', 'payroll')->update(['name' => 'HR']);
    }

    public function down(): void
    {
        DB::table('erp_modules')->where('code', 'payroll')->update(['name' => 'Payroll']);
        Schema::table('payroll_lines', fn (Blueprint $table) => $table->dropColumn('encashment_minor'));
        Schema::table('leaves', fn (Blueprint $table) => $table->dropColumn('type'));
        Schema::table('payroll_policies', fn (Blueprint $table) => $table->dropColumn(['day_basis', 'monthly_holidays', 'encash_holidays', 'weekly_off', 'open_from', 'open_to', 'casual_days', 'sick_days', 'earned_days', 'special_days', 'special_name', 'special_paid', 'salary_lock_hash', 'salary_lock_minutes', 'manager_sees_salary', 'lock_failures', 'lock_blocked_until']));
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_code_unique');
            $table->dropUnique('employees_nid_unique');
            $table->dropColumn(['code', 'photo_path', 'father_name', 'mother_name', 'address', 'nid', 'blood_group']);
        });
    }
};
