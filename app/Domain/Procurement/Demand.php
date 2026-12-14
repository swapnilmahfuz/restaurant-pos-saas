<?php

namespace App\Domain\Procurement;

use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Staff notes that change expected demand: promotions, seasons, weather and events. Weather is typed in; no weather service is called. */
final class Demand
{
    public const KINDS = ['promotion' => 'Promotion', 'season' => 'Season or festival', 'weather' => 'Weather', 'event' => 'Event nearby'];

    public static function list(Counter $counter)
    {
        return $counter->rows('demand_events')->orderByDesc('starts_on')->limit(100)->get();
    }

    public static function add(Counter $counter, array $input): void
    {
        abort_unless($counter->can('procurement.demand'), 403);
        if ($input['ends_on'] < $input['starts_on']) {
            throw ValidationException::withMessages(['ends_on' => 'The end date is before the start date.']);
        }
        $factor = (int) round((float) $input['change'] * 100) + 10000;   // +20 means 20% more demand, -30 means 30% less
        if ($factor < 1000 || $factor > 30000) {
            throw ValidationException::withMessages(['change' => 'Enter a change between -90 and +200 percent.']);
        }
        $id = DB::table('demand_events')->insertGetId($counter->scope() + ['kind' => $input['kind'], 'label' => trim($input['label']), 'starts_on' => $input['starts_on'], 'ends_on' => $input['ends_on'], 'factor_bp' => $factor, 'is_active' => true, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        $counter->audit('demand_event.added', ['demand_event_id' => $id, 'factor_bp' => $factor]);
    }

    public static function toggle(Counter $counter, int $id): void
    {
        abort_unless($counter->can('procurement.demand'), 403);
        $row = $counter->rows('demand_events')->where('id', $id)->lockForUpdate()->firstOrFail();
        $counter->rows('demand_events')->where('id', $id)->update(['is_active' => ! $row->is_active, 'updated_at' => now()]);
        $counter->audit('demand_event.toggled', ['demand_event_id' => $id, 'is_active' => ! $row->is_active]);
    }
}
