<?php

namespace App\Domain\Tables;

use App\Domain\Pos\Counter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Floors, areas and the 2D plan of each area. A branch has floors, a floor has areas, an area has its own plan and its own tables.
 * Table codes are unique inside the branch (dining_tables key). Everything here is scoped by the branch of the Counter.
 */
class Plan
{
    public const COLUMNS = 26;

    public const ROWS = 16;

    public const KINDS = ['wall', 'door', 'counter'];

    /** Block size (columns, rows) for a table of this many seats. */
    public static function size(int $seats, string $shape): array
    {
        if ($shape === 'round') {
            $side = $seats <= 2 ? 2 : ($seats <= 4 ? 3 : 4);

            return [$side, $side];
        }

        return $seats <= 2 ? [2, 2] : ($seats <= 4 ? [3, 3] : ($seats <= 6 ? [4, 3] : [5, 3]));
    }

    /** @return Collection<int, object> floors with their areas, in display order */
    public static function floors(Counter $counter): Collection
    {
        $areas = $counter->rows('floor_areas')->orderBy('position')->orderBy('id')->get()->groupBy('floor_id');

        return $counter->rows('floors')->orderBy('position')->orderBy('id')->get()->each(fn ($floor) => $floor->areas = $areas->get($floor->id, collect()));
    }

    /**
     * First visit by someone who manages tables: make a first floor and area, and place the tables that have no place yet.
     * Safe to repeat. Others never write here.
     */
    public static function prepare(Counter $counter): void
    {
        if (! $counter->can('tables.manage')) {
            return;
        }
        $needsFloor = ! $counter->rows('floors')->exists();
        $unplaced = $counter->rows('dining_tables')->whereNull('area_id')->exists();
        if (! $needsFloor && ! $unplaced) {
            return;
        }
        $counter->locked(function (Counter $locked) {
            if (! $locked->rows('floors')->exists()) {
                self::addFloor($locked, 'Main floor');
            }
            $area = $locked->rows('floor_areas')->orderBy('floor_id')->orderBy('position')->orderBy('id')->first();
            foreach ($locked->rows('dining_tables')->whereNull('area_id')->orderBy('code')->get() as $table) {
                self::place($locked, $table->id, $area->id);
            }
        });
    }

    public static function addFloor(Counter $counter, string $name): int
    {
        abort_unless($counter->can('tables.manage'), 403);
        if ($counter->rows('floors')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'This branch already has a floor with this name.']);
        }
        try {
            $id = DB::table('floors')->insertGetId($counter->scope() + ['name' => $name, 'position' => (int) $counter->rows('floors')->max('position') + 1, 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This branch already has a floor with this name.']);
        }
        self::addArea($counter, $id, 'Main area');
        $counter->audit('floor.added', ['floor_id' => $id, 'name' => $name]);

        return $id;
    }

    public static function addArea(Counter $counter, int $floorId, string $name): int
    {
        abort_unless($counter->can('tables.manage'), 403);
        $counter->rows('floors')->where('id', $floorId)->firstOrFail();
        if ($counter->rows('floor_areas')->where('floor_id', $floorId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'This floor already has an area with this name.']);
        }
        try {
            $id = DB::table('floor_areas')->insertGetId($counter->scope() + ['floor_id' => $floorId, 'name' => $name, 'position' => (int) $counter->rows('floor_areas')->where('floor_id', $floorId)->max('position') + 1, 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This floor already has an area with this name.']);
        }
        // the plan of a new area starts as an empty room: four outer walls
        foreach ([[0, 0, self::COLUMNS, 1], [0, self::ROWS - 1, self::COLUMNS, 1], [0, 0, 1, self::ROWS], [self::COLUMNS - 1, 0, 1, self::ROWS]] as [$x, $y, $w, $h]) {
            DB::table('plan_items')->insert($counter->scope() + ['area_id' => $id, 'kind' => 'wall', 'label' => null, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'created_at' => now(), 'updated_at' => now()]);
        }
        $counter->audit('floor.area_added', ['floor_id' => $floorId, 'area_id' => $id, 'name' => $name]);

        return $id;
    }

    public static function removeArea(Counter $counter, int $areaId): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $area = $counter->rows('floor_areas')->where('id', $areaId)->lockForUpdate()->firstOrFail();
        abort_if($counter->rows('dining_tables')->where('area_id', $areaId)->exists(), 409, 'This area still has tables. Move them to another area first.');
        abort_if($counter->rows('floor_areas')->where('floor_id', $area->floor_id)->count() < 2, 409, 'A floor needs at least one area. Remove the floor instead.');
        $counter->rows('plan_items')->where('area_id', $areaId)->delete();
        $counter->rows('floor_areas')->where('id', $areaId)->delete();
        $counter->audit('floor.area_removed', ['area_id' => $areaId, 'name' => $area->name]);
    }

    public static function removeFloor(Counter $counter, int $floorId): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $floor = $counter->rows('floors')->where('id', $floorId)->lockForUpdate()->firstOrFail();
        abort_if($counter->rows('floors')->count() < 2, 409, 'The branch needs at least one floor.');
        $areas = $counter->rows('floor_areas')->where('floor_id', $floorId)->pluck('id');
        abort_if($counter->rows('dining_tables')->whereIn('area_id', $areas)->exists(), 409, 'This floor still has tables. Move them to another area first.');
        $counter->rows('plan_items')->whereIn('area_id', $areas)->delete();
        $counter->rows('floor_areas')->where('floor_id', $floorId)->delete();
        $counter->rows('floors')->where('id', $floorId)->delete();
        $counter->audit('floor.removed', ['floor_id' => $floorId, 'name' => $floor->name]);
    }

    /** Put a table on an area's plan in the first free spot. */
    public static function place(Counter $counter, int $tableId, int $areaId): void
    {
        $counter->rows('floor_areas')->where('id', $areaId)->firstOrFail();
        $table = $counter->rows('dining_tables')->where('id', $tableId)->firstOrFail();
        [$w, $h] = self::size((int) $table->capacity, $table->shape ?? 'square');
        $blocks = self::blocks($counter, $areaId, $tableId);
        $spot = null;
        for ($y = 1; $y <= self::ROWS - 1 - $h && ! $spot; $y++) {
            for ($x = 1; $x <= self::COLUMNS - 1 - $w; $x++) {
                if (! self::collides($blocks, $x, $y, $w, $h)) {
                    $spot = [$x, $y];
                    break;
                }
            }
        }
        abort_if($spot === null, 409, 'There is no free space on this plan. Remove a block or use another area.');
        $counter->rows('dining_tables')->where('id', $tableId)->update(['area_id' => $areaId, 'plan_x' => $spot[0], 'plan_y' => $spot[1], 'plan_w' => $w, 'plan_h' => $h, 'updated_at' => now()]);
    }

    /** Everything on an area's plan that other blocks may not overlap: walls, bar counters and the other tables. */
    private static function blocks(Counter $counter, int $areaId, ?int $exceptTable = null): array
    {
        $items = $counter->rows('plan_items')->where('area_id', $areaId)->whereIn('kind', ['wall', 'counter'])->get(['x', 'y', 'w', 'h'])->map(fn ($row) => (array) $row)->all();
        $tables = $counter->rows('dining_tables')->where('area_id', $areaId)->whereNotNull('plan_x')->when($exceptTable, fn ($query) => $query->where('id', '!=', $exceptTable))
            ->get(['plan_x as x', 'plan_y as y', 'plan_w as w', 'plan_h as h'])->map(fn ($row) => (array) $row)->all();

        return [...$items, ...$tables];
    }

    private static function collides(array $blocks, int $x, int $y, int $w, int $h): bool
    {
        foreach ($blocks as $b) {
            if ($x < $b['x'] + $b['w'] && $b['x'] < $x + $w && $y < $b['y'] + $b['h'] && $b['y'] < $y + $h) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save the layout the owner arranged for one area: where the tables stand and the walls, doors and counters.
     * The browser sends the whole layout; every block is checked here.
     */
    public static function saveLayout(Counter $counter, int $areaId, array $tables, array $items): void
    {
        abort_unless($counter->can('tables.manage'), 403);
        $counter->rows('floor_areas')->where('id', $areaId)->lockForUpdate()->firstOrFail();
        $inside = fn (array $b) => $b['x'] >= 0 && $b['y'] >= 0 && $b['w'] >= 1 && $b['h'] >= 1 && $b['x'] + $b['w'] <= self::COLUMNS && $b['y'] + $b['h'] <= self::ROWS;
        $ids = collect($tables)->pluck('id');
        abort_if($ids->count() !== $ids->unique()->count(), 422, 'A table appears twice in the layout.');
        $own = $counter->rows('dining_tables')->where('area_id', $areaId)->pluck('id');
        abort_if($ids->diff($own)->isNotEmpty() || $own->diff($ids)->isNotEmpty(), 409, 'The tables of this area changed. Reload the page and arrange again.');

        $solid = [];
        foreach ([...$tables, ...array_filter($items, fn ($item) => $item['kind'] !== 'wall' && $item['kind'] !== 'door')] as $block) {
            abort_unless($inside($block), 422, 'A block is outside the plan.');
            $solid[] = $block;
        }
        foreach ($items as $item) {
            abort_unless(in_array($item['kind'], self::KINDS, true) && $inside($item), 422, 'A wall, door or counter is outside the plan.');
        }
        // tables and counters may not overlap each other or any wall
        $walls = array_values(array_filter($items, fn ($item) => $item['kind'] === 'wall'));
        foreach ($solid as $index => $block) {
            abort_if(self::collides([...array_slice($solid, 0, $index), ...$walls], $block['x'], $block['y'], $block['w'], $block['h']), 422, 'Blocks cannot overlap. Move them apart and save again.');
        }

        foreach ($tables as $table) {
            $counter->rows('dining_tables')->where('id', $table['id'])->update(['plan_x' => $table['x'], 'plan_y' => $table['y'], 'plan_w' => $table['w'], 'plan_h' => $table['h'], 'updated_at' => now()]);
        }
        $counter->rows('plan_items')->where('area_id', $areaId)->delete();
        foreach ($items as $item) {
            DB::table('plan_items')->insert($counter->scope() + ['area_id' => $areaId, 'kind' => $item['kind'], 'label' => $item['label'] ?? null, 'x' => $item['x'], 'y' => $item['y'], 'w' => $item['w'], 'h' => $item['h'], 'created_at' => now(), 'updated_at' => now()]);
        }
        $counter->audit('floor.layout_saved', ['area_id' => $areaId, 'tables' => count($tables), 'items' => count($items)]);
    }
}
