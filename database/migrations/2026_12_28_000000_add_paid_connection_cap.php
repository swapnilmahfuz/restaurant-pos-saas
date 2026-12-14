<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->unsignedBigInteger('paid_connection_cap_minor')->nullable();   // Super Admin ceiling on the monthly cost of enabled paid connections; null = none allowed
        });
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropColumn('paid_connection_cap_minor');
        });
    }
};
