<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // platform-wide service keys entered by the Super Admin (SMS, gateway, weather...). The value is encrypted and never shown again.
        Schema::create('platform_secrets', function (Blueprint $table) {
            $table->id();
            $table->string('slot', 20)->unique();
            $table->text('value');                                  // encrypted
            $table->foreignId('updated_by');
            $table->timestamps();
            $table->foreign('updated_by')->references('id')->on('central_admins')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_secrets');
    }
};
