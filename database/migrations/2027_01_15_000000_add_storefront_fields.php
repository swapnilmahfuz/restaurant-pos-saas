<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Storefront: a cover photo and cuisine line per branch, and the marketplace listing choice (owner opts in, central can block). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('delivery_cover_path', 120)->nullable();
            $table->string('delivery_cuisine', 80)->nullable();
            $table->boolean('marketplace_listed')->default(false);
            $table->boolean('marketplace_blocked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['delivery_cover_path', 'delivery_cuisine', 'marketplace_listed', 'marketplace_blocked']));
    }
};
