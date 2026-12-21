<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Late rules: minutes of grace that are not counted, and the lateness from which the report marks a day red. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_policies', function (Blueprint $table) {
            $table->unsignedTinyInteger('late_grace_minutes')->default(5);
            $table->unsignedTinyInteger('late_red_minutes')->default(15);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_policies', fn (Blueprint $table) => $table->dropColumn(['late_grace_minutes', 'late_red_minutes']));
    }
};
