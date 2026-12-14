<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Visitor call-back requests from the public landing page, and the restaurants a Super Admin chose to show in the client list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_requests', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 30);
            $table->string('restaurant_name')->nullable();
            $table->string('status', 20)->default('new');
            $table->timestamp('contacted_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        Schema::table('restaurants', fn (Blueprint $table) => $table->boolean('show_on_landing')->default(false));
    }

    public function down(): void
    {
        Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn('show_on_landing'));
        Schema::dropIfExists('demo_requests');
    }
};
