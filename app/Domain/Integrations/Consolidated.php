<?php

namespace App\Domain\Integrations;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use App\Domain\Reports\Sales;
use Illuminate\Support\Facades\DB;

/** Owner-only view across branches: sales (production or sandbox, never mixed) and active expenses per branch. */
final class Consolidated
{
    public static function rows(Counter $counter, string $from, string $to): array
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $staff = $counter->staff;
        $production = $staff->restaurant->tenant_type === 'production';
        $out = [];
        foreach ($staff->activeBranches()->orderBy('name')->get() as $branch) {
            $codes = app(ModuleAccess::class)->forBranch($staff, (string) $branch->id)->pluck('code');
            if (! $codes->contains('reports') || ! $codes->contains('pos')) {
                continue;
            }
            $sales = (new Sales($staff->restaurant_id, $production, [['id' => $branch->id, 'name' => $branch->name, 'cutoff' => $branch->business_day_cutoff ?? '00:00']]))->summary($from, $to);
            $expenses = (int) DB::table('expenses')->where('restaurant_id', $staff->restaurant_id)->where('branch_id', $branch->id)->where('status', 'active')->whereBetween('expense_date', [$from, $to])->sum('amount_minor');
            $out[] = ['name' => $branch->name, 'gross' => $sales['gross'], 'refunds' => $sales['refunds'], 'bills' => $sales['bills'], 'expenses' => $expenses, 'margin' => $sales['gross'] - $sales['refunds'] - $expenses];
        }

        return $out;
    }
}
