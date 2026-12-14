<?php

namespace App\Domain\Payroll;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * D57: a signed event from an enabled attendance-device connection marks attendance by itself. The body is JSON
 * {"device_user_id": "17", "at": "2027-01-10T09:02:11+06:00"}. The first scan of a day is the check-in, later scans move the
 * check-out. A day a person already recorded or corrected is never touched, nor a month whose payroll is approved.
 */
final class DeviceCheckIn
{
    /** @return string a short outcome for the event log */
    public static function handle(object $integration, string $body): string
    {
        if ($integration->kind !== 'attendance_device') {
            return 'logged';
        }
        $data = json_decode($body, true);
        $deviceId = is_array($data) ? ($data['device_user_id'] ?? null) : null;
        try {
            $at = is_array($data) && is_string($data['at'] ?? null) ? Carbon::parse($data['at'])->timezone('Asia/Dhaka') : null;
        } catch (\Throwable) {
            $at = null;
        }
        if (! is_string($deviceId) && ! is_int($deviceId) || $at === null) {
            return 'ignored: unreadable check-in';
        }
        if ($at->gt(now()->addMinutes(5)) || $at->lt(now()->subDay())) {
            return 'ignored: check-in time out of range';
        }

        return DB::transaction(function () use ($integration, $deviceId, $at): string {
            $employee = DB::table('employees')->where('restaurant_id', $integration->restaurant_id)->where('device_user_id', (string) $deviceId)->where('is_active', true)->lockForUpdate()->first();
            if (! $employee) {
                return 'ignored: unknown device user';
            }
            $date = $at->toDateString();
            $branch = $integration->branch_id ?? $employee->primary_branch_id;
            if ($date < $employee->joined_on || ($employee->left_on && $date > $employee->left_on)) {
                return 'ignored: employee not employed that day';
            }
            if (! DB::table('employee_branches')->where('employee_id', $employee->id)->where('branch_id', $branch)->exists()) {
                return 'ignored: employee not assigned to this branch';
            }
            if (DB::table('payroll_runs')->where('restaurant_id', $integration->restaurant_id)->where('month', substr($date, 0, 7))->whereIn('status', ['approved', 'finalized'])->exists()) {
                return 'ignored: payroll month is locked';
            }
            $time = $at->format('H:i');
            $row = DB::table('attendance')->where('employee_id', $employee->id)->where('work_date', $date)->lockForUpdate()->first();
            if ($row && $row->source !== 'device') {
                return 'ignored: a person already recorded this day';
            }
            if (! $row) {
                DB::table('attendance')->insert([
                    'restaurant_id' => $integration->restaurant_id, 'branch_id' => $branch, 'employee_id' => $employee->id, 'work_date' => $date, 'status' => 'present',
                    'check_in' => $time, 'source' => 'device', 'recorded_by' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $before = null;
            } elseif ($time > ($row->check_in ?? '00:00') && $time !== $row->check_out) {
                DB::table('attendance')->where('id', $row->id)->update(['check_out' => $time, 'updated_at' => now()]);
                $before = ['status' => $row->status, 'check_in' => $row->check_in, 'check_out' => $row->check_out];
            } else {
                return 'ignored: nothing new for this day';
            }
            DB::table('attendance_events')->insert([
                'restaurant_id' => $integration->restaurant_id, 'employee_id' => $employee->id, 'work_date' => $date, 'before' => $before === null ? null : json_encode($before),
                'after' => json_encode(['status' => 'present', 'time' => $time]), 'reason' => 'device: '.$integration->label, 'staff_id' => null, 'created_at' => now(),
            ]);

            return $row ? 'check-out recorded' : 'check-in recorded';
        });
    }
}
