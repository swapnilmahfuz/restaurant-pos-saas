<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How big the writing is on the kitchen token and the money receipt, per branch, in percent of the normal size (50 to 160). */
return new class extends Migration
{
    private const COLUMNS = ['kot_item_pct', 'kot_token_pct', 'kot_text_pct', 'receipt_text_pct', 'receipt_token_pct'];

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->unsignedSmallInteger($column)->default(100);
            }
        });
        foreach (self::COLUMNS as $column) {
            if (DB::getDriverName() !== 'sqlite') {
                DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_{$column}_check CHECK ({$column} BETWEEN 50 AND 160)");
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (DB::getDriverName() !== 'sqlite') {
                DB::statement("ALTER TABLE branches DROP CONSTRAINT branches_{$column}_check");
            }
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
