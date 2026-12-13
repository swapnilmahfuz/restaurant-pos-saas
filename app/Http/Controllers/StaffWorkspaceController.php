<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaffWorkspaceController
{
    public function index(Request $request): View|RedirectResponse
    {
        $staff = $request->user('staff');

        // Owners and managers land on the sales dashboard when they work in one branch that has Reports (open the branch list with ?workspace=1).
        $branches = $staff->activeBranches()->orderBy('name')->get();
        if (! $request->has('workspace') && in_array($staff->role, ['owner', 'manager'], true) && $branches->count() === 1) {
            $codes = app(ModuleAccess::class)->forBranch($staff, (string) $branches->first()->id)->pluck('code');
            if ($codes->contains('reports') && $codes->contains('pos') && Counter::open($staff, (string) $branches->first()->id) && Counter::reports($staff, (string) $branches->first()->id)->can('reports.view')) {
                return redirect()->route('staff.reports.dashboard', $branches->first());
            }
        }

        return view('staff.home', [
            'restaurant' => $staff->restaurant,
            'staff' => $staff,
            'branchRequests' => $staff->role === 'owner'
                ? $staff->branches()->where('branches.approval_status', '!=', 'approved')->orderBy('name')->get()
                : collect(),
            'branches' => $staff->activeBranches()->orderBy('name')->get(),
        ]);
    }

    public function show(Request $request, string $branch, ModuleAccess $access): View
    {
        $staff = $request->user('staff');

        return view('staff.branch', [
            'restaurant' => $staff->restaurant,
            'branch' => $staff->activeBranches()->findOrFail($branch),
            'modules' => $access->forBranch($staff, $branch),
        ]);
    }

    public function module(Request $request, string $branch, string $module, ModuleAccess $access): View
    {
        $staff = $request->user('staff');
        $outlet = $staff->activeBranches()->findOrFail($branch);
        $licensed = $access->forBranch($staff, $branch)->firstWhere('code', $module);
        abort_unless($licensed, 403);

        return view('staff.module', ['module' => $licensed, 'branch' => $outlet]);
    }
}
