<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D57: signed attendance-device check-ins write attendance without a signed-in person, so the recorder may be empty. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('device_user_id', 40)->nullable();
            $table->unique(['restaurant_id', 'device_user_id'], 'employees_device_user_unique');
        });
        Schema::table('attendance', function (Blueprint $table): void {
            $table->unsignedBigInteger('recorded_by')->nullable()->change();
            $table->string('source', 6)->default('manual');                    // manual | device
        });
        Schema::table('attendance_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('staff_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique('employees_device_user_unique');
            $table->dropColumn('device_user_id');
        });
    }
};
