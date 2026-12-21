<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily attendance with the time of arrival. Someone marked present without a time came at the start time: the shift start from
 * the roster, or the owner's default opening time. Late minutes run from the start time, and arriving within the grace period
 * is on time. Lateness is only counted and shown (report, red from the owner's limit); it never changes salary.
 */
final class Attendance
{
    public const RED = [10, 15, 20, 30];

    public const GRACE = [0, 5, 10, 15];

    public static function rules(Counter $counter): array
    {
        $p = Salary::row($counter->staff->restaurant_id);

        return ['start' => $p->open_from ?? '10:00', 'grace' => (int) ($p->late_grace_minutes ?? 5), 'red' => (int) ($p->late_red_minutes ?? 15)];
    }

    public static function saveRules(Counter $counter, string $start, int $grace, int $red): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner changes the attendance rules.');
        abort_unless(in_array($red, self::RED, true) && $grace >= 0 && $grace <= 30, 422);
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], ['open_from' => $start, 'late_grace_minutes' => $grace, 'late_red_minutes' => $red, 'updated_by' => $counter->staff->id, 'updated_at' => now(), 'created_at' => now()]);
        $counter->audit('attendance.rules_saved', ['start' => $start, 'grace' => $grace, 'red' => $red]);
    }

    /** When the person's day starts: the rostered shift's start, else the default start time. */
    public static function startTime(Counter $counter, int $employee, string $date): string
    {
        $shift = DB::table('roster_entries as r')->join('shifts as s', fn ($j) => $j->on('s.restaurant_id', '=', 'r.restaurant_id')->on('s.id', '=', 'r.shift_id'))
            ->where('r.employee_id', $employee)->where('r.work_date', $date)->where('r.is_off', false)->value('s.starts_at');

        return $shift ?: self::rules($counter)['start'];
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    /** Minutes late, 0 when on time or inside the grace period. */
    public static function late(string $start, ?string $in, int $grace): int
    {
        if (blank($in)) {
            return 0;
        }
        $delay = self::minutes($in) - self::minutes($start);

        return $delay > $grace ? $delay : 0;
    }

    /** @return Collection<int,object> everyone employed here on the day, with start, entry time and lateness */
    public static function day(Counter $counter, string $date)
    {
        $rules = self::rules($counter);
        $marks = DB::table('attendance')->where('restaurant_id', $counter->staff->restaurant_id)->where('branch_id', $counter->branch->id)->where('work_date', $date)->get()->keyBy('employee_id');

        return Hr::employees($counter, true)->filter(fn ($e) => in_array((int) $counter->branch->id, Hr::assignments($e->id), true) && substr($e->joined_on, 0, 10) <= $date && (! $e->left_on || substr($e->left_on, 0, 10) >= $date))->values()->map(function ($e) use ($counter, $date, $rules, $marks) {
            $row = $marks->get($e->id);
            $start = self::startTime($counter, $e->id, $date);
            $late = $row && $row->status !== 'absent' ? self::late($start, $row->check_in, $rules['grace']) : 0;

            return (object) ['employee' => $e, 'start' => $start, 'mark' => $row, 'late' => $late, 'red' => $late >= $rules['red'] && $late > 0];
        });
    }

    /** Per person for a month: present, absent, late days, red days, late minutes. */
    public static function month(Counter $counter, string $month)
    {
        $rules = self::rules($counter);
        $from = $month.'-01';
        $to = Carbon::parse($from)->endOfMonth()->toDateString();
        $marks = DB::table('attendance')->where('restaurant_id', $counter->staff->restaurant_id)->where('branch_id', $counter->branch->id)->whereBetween('work_date', [$from, $to])->get()->groupBy('employee_id');

        return Hr::employees($counter)->filter(fn ($e) => in_array((int) $counter->branch->id, Hr::assignments($e->id), true))->values()->map(function ($e) use ($counter, $marks, $rules) {
            $sum = (object) ['employee' => $e, 'present' => 0, 'absent' => 0, 'late_days' => 0, 'red_days' => 0, 'late_minutes' => 0];
            foreach ($marks->get($e->id, collect()) as $m) {
                if ($m->status === 'absent') {
                    $sum->absent++;

                    continue;
                }
                $sum->present++;
                $late = self::late(self::startTime($counter, $e->id, substr($m->work_date, 0, 10)), $m->check_in, $rules['grace']);
                if ($late > 0) {
                    $sum->late_days++;
                    $sum->late_minutes += $late;
                    $sum->red_days += $late >= $rules['red'] ? 1 : 0;
                }
            }

            return $sum;
        })->filter(fn ($s) => $s->present + $s->absent > 0 || $s->employee->is_active)->values();
    }
}
