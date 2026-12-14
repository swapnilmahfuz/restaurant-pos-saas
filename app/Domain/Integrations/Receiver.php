<?php

namespace App\Domain\Integrations;

use App\Domain\Payroll\DeviceCheckIn;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Signed inbound events (device and gateway callbacks). The sender signs "timestamp.eventId.body" with HMAC-SHA256 using the
 * integration secret. Events outside a five minute window, with a bad signature, or repeating an event id are refused.
 * Gateway and other events are only verified and logged; attendance-device events also mark attendance (DeviceCheckIn).
 */
final class Receiver
{
    public const WINDOW = 300;

    public const MAX_BYTES = 16384;

    /** @return array{0:int,1:string} HTTP status and short message */
    public static function accept(string $publicId, ?string $timestamp, ?string $eventId, ?string $signature, string $body): array
    {
        $row = DB::table('integrations')->where('public_id', $publicId)->first();
        if (! $row || $row->status !== 'enabled') {
            return [404, 'Unknown endpoint.'];
        }
        $hash = hash('sha256', $body);
        $reject = function (string $reason, int $status) use ($row, $hash): array {
            DB::table('integration_events')->insertOrIgnore(['restaurant_id' => $row->restaurant_id, 'integration_id' => $row->id, 'event_id' => 'rejected-'.bin2hex(random_bytes(8)), 'outcome' => 'rejected', 'reason' => $reason, 'payload_sha256' => $hash, 'received_at' => now()]);

            return [$status, $reason];
        };
        if (strlen($body) > self::MAX_BYTES) {
            return $reject('Body too large.', 413);
        }
        if (! $timestamp || ! ctype_digit($timestamp) || ! $eventId || ! preg_match('/\A[A-Za-z0-9_-]{8,80}\z/', $eventId) || ! $signature) {
            return $reject('Missing or malformed headers.', 400);
        }
        if (abs(time() - (int) $timestamp) > self::WINDOW) {
            return $reject('Timestamp outside the allowed window.', 400);
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$eventId.'.'.$body, Crypt::decryptString($row->secret));
        if (! hash_equals($expected, strtolower($signature))) {
            return $reject('Bad signature.', 401);
        }
        try {
            DB::table('integration_events')->insert(['restaurant_id' => $row->restaurant_id, 'integration_id' => $row->id, 'event_id' => $eventId, 'outcome' => 'accepted', 'payload_sha256' => $hash, 'payload' => $body, 'received_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return [409, 'Repeated event.'];
        }

        $outcome = DeviceCheckIn::handle($row, $body);
        DB::table('integration_events')->where('integration_id', $row->id)->where('event_id', $eventId)->update(['reason' => $outcome]);

        return [202, 'Accepted.'];
    }
}
