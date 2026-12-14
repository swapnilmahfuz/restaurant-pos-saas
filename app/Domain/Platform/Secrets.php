<?php

namespace App\Domain\Platform;

use App\Domain\Commercial\CommercialAudit;
use App\Models\CentralAdmin;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Platform service keys (SMS, payment gateway, weather...). Written by the Super Admin only; stored encrypted; never displayed or logged. */
final class Secrets
{
    public const SLOTS = [
        'messaging' => 'SMS or messaging provider key', 'payment_gateway' => 'Payment gateway key', 'weather' => 'Weather feed key',
        'accounting' => 'Accounting export key', 'attendance_device' => 'Attendance device key',
    ];

    public static function status(): array
    {
        $set = DB::table('platform_secrets')->pluck('updated_at', 'slot');

        return collect(self::SLOTS)->map(fn (string $label, string $slot) => ['label' => $label, 'updated_at' => $set[$slot] ?? null])->all();
    }

    public static function put(CentralAdmin $admin, string $slot, ?string $value): void
    {
        abort_unless(isset(self::SLOTS[$slot]), 404);
        DB::transaction(function () use ($admin, $slot, $value): void {
            if ($value === null || $value === '') {
                DB::table('platform_secrets')->where('slot', $slot)->delete();
            } else {
                DB::table('platform_secrets')->upsert(
                    ['slot' => $slot, 'value' => Crypt::encryptString($value), 'updated_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()],
                    ['slot'], ['value', 'updated_by', 'updated_at'],
                );
            }
            CommercialAudit::record($value ? 'platform.secret_set' : 'platform.secret_cleared', $admin, null, details: ['slot' => $slot]);   // the value is never recorded
        });
    }

    /** For server-side use only (a future provider call). */
    public static function get(string $slot): ?string
    {
        $value = DB::table('platform_secrets')->where('slot', $slot)->value('value');

        return $value === null ? null : Crypt::decryptString($value);
    }
}
