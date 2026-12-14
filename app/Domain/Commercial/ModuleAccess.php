<?php

namespace App\Domain\Commercial;

use App\Models\Staff;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ModuleAccess
{
    public function forRestaurant(Staff $staff): Collection
    {
        if (! $staff->is_active || ! $staff->restaurant()->operational()->exists()) {
            return collect();
        }

        return DB::table('erp_modules')
            ->join('restaurant_entitlements', 'erp_modules.id', '=', 'restaurant_entitlements.erp_module_id')
            ->where('restaurant_entitlements.restaurant_id', $staff->restaurant_id)
            ->where('restaurant_entitlements.is_enabled', true)
            ->where('erp_modules.is_enabled', true)
            ->select('erp_modules.*')
            ->orderBy('erp_modules.name')->get()
            ->filter(fn ($module) => in_array($staff->role, ModuleCatalog::MODULES[$module->code][2] ?? [], true));
    }

    public function forBranch(Staff $staff, string $branch): Collection
    {
        if (! $staff->activeBranches()->whereKey($branch)->exists()) {
            return collect();
        }

        $enabled = DB::table('branch_entitlements')->where('restaurant_id', $staff->restaurant_id)
            ->where('branch_id', $branch)->where('is_enabled', true)->pluck('erp_module_id');

        return $this->forRestaurant($staff)->whereIn('id', $enabled);
    }

    /** Public pages have no staff member: the branch must be live and the module granted at all three levels. */
    public function branchHasModule(int $restaurant, int $branch, string $code): bool
    {
        $live = DB::table('restaurants')->where('id', $restaurant)
            ->where('is_active', true)->where('approval_status', 'approved')->whereNull('retired_at')
            ->where(fn ($access) => $access
                ->where(fn ($production) => $production->where('tenant_type', 'production')->whereNull('access_expires_at'))
                ->orWhere('access_expires_at', '>', now()))
            ->exists()
            && DB::table('branches')->where('restaurant_id', $restaurant)->where('id', $branch)->where('is_active', true)->where('approval_status', 'approved')->exists();

        return $live && DB::table('erp_modules')->where('erp_modules.code', $code)->where('erp_modules.is_enabled', true)
            ->join('restaurant_entitlements as r', fn ($join) => $join->on('r.erp_module_id', '=', 'erp_modules.id')->where('r.restaurant_id', $restaurant)->where('r.is_enabled', true))
            ->join('branch_entitlements as b', fn ($join) => $join->on('b.erp_module_id', '=', 'erp_modules.id')->where('b.restaurant_id', $restaurant)->where('b.branch_id', $branch)->where('b.is_enabled', true))
            ->exists();
    }

    public function authorizeExternalActivity(Staff $staff): void
    {
        abort_unless($staff->is_active && $staff->restaurant()->operational()->where('tenant_type', 'production')->exists(), 403);
    }
}
