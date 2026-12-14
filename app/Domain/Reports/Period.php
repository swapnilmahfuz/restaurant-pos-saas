<?php

namespace App\Domain\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Business-date ranges for reports. Dates are Asia/Dhaka business days that start at the branch's cut-off time (D13).
 * The week starts on Saturday (decision D24, to be confirmed by the owner); change WEEK_START to switch.
 */
final class Period
{
    public const TZ = 'Asia/Dhaka';

    public const WEEK_START = Carbon::SATURDAY;

    public const RANGES = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'last_week' => 'Last week',
        'month' => 'This month', 'lifetime' => 'Lifetime',
    ];

    /** The business date a stored (UTC) timestamp belongs to. */
    public static function businessDate(string $timestamp, string $cutoff): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $cutoff));

        return Carbon::parse($timestamp, 'UTC')->setTimezone(self::TZ)->subHours($hour)->subMinutes($minute)->toDateString();
    }

    public static function today(string $cutoff): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $cutoff));

        return now(self::TZ)->subHours($hour)->subMinutes($minute)->toDateString();
    }

    /** @return array{0:string,1:string,2:string} from date, to date (inclusive) and a label */
    public static function resolve(?string $range, ?string $from, ?string $to, string $cutoff): array
    {
        if ($from !== null && $from !== '' && $to !== null && $to !== '') {
            $start = Carbon::createFromFormat('!Y-m-d', $from);
            $end = Carbon::createFromFormat('!Y-m-d', $to);
            if ($start->gt($end)) {
                throw ValidationException::withMessages(['from' => 'The From date must not be after the To date.']);
            }
            if ($start->diffInDays($end) > 1100) {
                throw ValidationException::withMessages(['to' => 'Choose a range of at most three years.']);
            }

            return [$start->toDateString(), $end->toDateString(), $start->format('d M Y').' to '.$end->format('d M Y')];
        }
        $today = Carbon::createFromFormat('!Y-m-d', self::today($cutoff));
        $range = array_key_exists((string) $range, self::RANGES) ? $range : 'today';
        $weekStart = $today->copy()->startOfWeek(self::WEEK_START);
        [$start, $end] = match ($range) {
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'week' => [$weekStart, $today],
            'last_week' => [$weekStart->copy()->subWeek(), $weekStart->copy()->subDay()],
            'month' => [$today->copy()->startOfMonth(), $today],
            'lifetime' => [Carbon::create(2020, 1, 1), $today],
            default => [$today, $today],
        };

        return [$start->toDateString(), $end->toDateString(), self::RANGES[$range]];
    }

    /** UTC [from, to) timestamps covering the business dates, as the database stores them. */
    public static function window(string $from, string $to, string $cutoff): array
    {
        $start = Carbon::parse($from.' '.$cutoff.':00', self::TZ)->utc();
        $end = Carbon::parse($to.' '.$cutoff.':00', self::TZ)->addDay()->utc();

        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /** Group key for a business date: day, week (starting WEEK_START), month or year. */
    public static function bucket(string $date, string $by): string
    {
        $day = Carbon::createFromFormat('!Y-m-d', $date);

        return match ($by) {
            'week' => $day->startOfWeek(self::WEEK_START)->toDateString(),
            'month' => $day->format('Y-m'),
            'year' => $day->format('Y'),
            default => $day->toDateString(),
        };
    }
}
