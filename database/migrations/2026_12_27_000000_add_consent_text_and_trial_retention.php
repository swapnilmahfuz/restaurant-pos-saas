<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->string('customer_consent_text', 300)->nullable();
            $table->unsignedSmallInteger('trial_retention_days')->default(10);
            $table->timestamp('purged_at')->nullable();
        });
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE restaurants ADD CONSTRAINT restaurants_retention_chk CHECK (trial_retention_days BETWEEN 0 AND 365)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE restaurants DROP CONSTRAINT restaurants_retention_chk');
        }
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropColumn(['customer_consent_text', 'trial_retention_days', 'purged_at']);
        });
    }
};
