<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many seats sit on each side of a table block on the plan (null = the default split). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $table->unsignedSmallInteger('seats_'.$side)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropColumn(['seats_top', 'seats_right', 'seats_bottom', 'seats_left']);
        });
    }
};
