<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('site_settings')->where('name', 'call_phone')->exists()) {
            DB::table('site_settings')->insert(['name' => 'call_phone', 'value' => '01997509956', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('site_settings')->where('name', 'call_phone')->where('value', '01997509956')->delete();
    }
};
