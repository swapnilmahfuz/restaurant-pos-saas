<?php

namespace App\Domain\Reports;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;

/** Which branches a report covers: the current branch, or (owner only) every branch where the owner holds Reports and POS. */
final class Scope
{
    public static function sales(Counter $counter, bool $all): Sales
    {
        $staff = $counter->staff;
        $branches = [['id' => $counter->branch->id, 'name' => $counter->branch->name, 'cutoff' => $counter->branch->business_day_cutoff ?? '00:00']];
        if ($all) {
            abort_unless($staff->role === 'owner', 403);
            $branches = [];
            foreach ($staff->activeBranches()->orderBy('name')->get() as $branch) {
                $codes = app(ModuleAccess::class)->forBranch($staff, (string) $branch->id)->pluck('code');
                if ($codes->contains('reports') && $codes->contains('pos')) {
                    $branches[] = ['id' => $branch->id, 'name' => $branch->name, 'cutoff' => $branch->business_day_cutoff ?? '00:00'];
                }
            }
        }

        return new Sales($staff->restaurant_id, $staff->restaurant->tenant_type === 'production', $branches);
    }
}
