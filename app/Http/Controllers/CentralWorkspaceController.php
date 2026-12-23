<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\ModuleCatalog;
use App\Domain\Pos\Money;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CentralWorkspaceController
{
    /** The first screen: what needs a person today, then the platform in numbers. */
    public function index(): View
    {
        $pendingRestaurants = Restaurant::query()->where('approval_status', 'pending')->orderBy('name')->get(['id', 'name']);
        $pendingBranches = DB::table('branches as b')->join('restaurants as r', 'r.id', '=', 'b.restaurant_id')->where('b.approval_status', 'pending')
            ->orderBy('r.name')->get(['r.id as restaurant_id', 'r.name as restaurant', 'b.name as branch']);
        $endingTrials = Restaurant::query()->where('tenant_type', 'trial')->whereNull('retired_at')->whereNotNull('access_expires_at')
            ->where('access_expires_at', '<=', now()->addDays(7))->orderBy('access_expires_at')->get(['id', 'name', 'access_expires_at']);
        $live = Restaurant::query()->whereNull('retired_at')->where('tenant_type', '!=', 'demo');

        return view('central.home', [
            'pendingRestaurants' => $pendingRestaurants,
            'pendingBranches' => $pendingBranches,
            'endingTrials' => $endingTrials,
            'newRequests' => DB::table('demo_requests')->where('status', 'new')->count(),
            'counts' => [
                'restaurants' => (clone $live)->count(),
                'branches' => DB::table('branches as b')->join('restaurants as r', 'r.id', '=', 'b.restaurant_id')->whereNull('r.retired_at')->where('r.tenant_type', '!=', 'demo')->count(),
                'trials' => (clone $live)->where('tenant_type', 'trial')->count(),
                'expiring' => (clone $live)->whereNotNull('access_expires_at')->whereBetween('access_expires_at', [now(), now()->addDays(30)])->count(),
            ],
            'activity' => DB::table('commercial_audit_events as e')->leftJoin('restaurants as r', 'r.id', '=', 'e.restaurant_id')->latest('e.id')->limit(8)->get(['e.created_at', 'e.event', 'r.name as restaurant']),
        ]);
    }

    /** All restaurants, with a search box and a few ready filters. */
    public function restaurants(Request $request): View
    {
        $filter = in_array($request->query('f'), ['active', 'pending', 'trial'], true) ? $request->query('f') : 'all';
        $term = trim((string) $request->query('q', ''));

        return view('central.restaurants', [
            'filter' => $filter,
            'term' => $term,
            'restaurants' => Restaurant::query()->withCount('branches')
                ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match
                    ->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')->orWhere('email', 'like', '%'.addcslashes($term, '%_\\').'%')
                    ->orWhereHas('staff', fn ($staff) => $staff->where('email', 'like', '%'.addcslashes($term, '%_\\').'%'))))
                ->when($filter === 'active', fn ($query) => $query->operational())
                ->when($filter === 'trial', fn ($query) => $query->where('tenant_type', 'trial')->whereNull('retired_at'))
                ->when($filter === 'pending', fn ($query) => $query->where(fn ($matches) => $matches
                    ->where('approval_status', 'pending')
                    ->orWhereHas('branches', fn ($branches) => $branches->where('approval_status', 'pending'))))
                ->orderBy('name')->orderBy('id')->simplePaginate(25)->withQueryString(),
        ]);
    }

    /** Requests that need a person: approvals and demo calls. */
    public function inbox(): View
    {
        return view('central.inbox', [
            'pendingRestaurants' => Restaurant::query()->where('approval_status', 'pending')->orderBy('name')->get(['id', 'name', 'email']),
            'pendingBranches' => DB::table('branches as b')->join('restaurants as r', 'r.id', '=', 'b.restaurant_id')->where('b.approval_status', 'pending')
                ->orderBy('r.name')->get(['r.id as restaurant_id', 'r.name as restaurant', 'b.name as branch']),
            'requests' => DB::table('demo_requests')->where('status', 'new')->orderByDesc('created_at')->limit(100)->get(),
        ]);
    }

    public function show(Request $request, Restaurant $restaurant): View
    {
        return view('central.restaurant', [
            'tab' => in_array($request->query('tab'), ['branches', 'people', 'licences', 'activity'], true) ? $request->query('tab') : 'overview',
            'restaurant' => $restaurant,
            'branches' => $restaurant->branches()->orderBy('name')->get(),
            'modules' => DB::table('erp_modules')->orderBy('name')->get(),
            'restaurantGrants' => DB::table('restaurant_entitlements')->where('restaurant_id', $restaurant->id)->pluck('is_enabled', 'erp_module_id'),
            'branchGrants' => DB::table('branch_entitlements')->where('restaurant_id', $restaurant->id)->get()->groupBy('branch_id'),
            'audit' => DB::table('commercial_audit_events')->where('restaurant_id', $restaurant->id)->latest('id')->limit(20)->get(),
            'roles' => ModuleCatalog::ROLES,
            'staff' => $restaurant->staff()->with('branches')->orderBy('name')->get(),
        ]);
    }

    public function createRestaurant(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254'],
        ]);
        $input['email'] = Str::lower($input['email']);

        try {
            $restaurant = DB::transaction(function () use ($request, $input) {
                $created = Restaurant::create($input);
                CommercialAudit::record('restaurant.approved', $request->user('central'), $created, details: ['source' => 'central']);

                return $created;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This restaurant email is already registered.']);
        }

        return to_route('central.restaurants.show', $restaurant);
    }

    public function createBranch(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:255']]);

        try {
            DB::transaction(function () use ($request, $restaurant, $input) {
                $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
                abort_unless($tenant->approval_status === 'approved' && ! $tenant->retired_at && $tenant->tenant_type !== 'demo', 409);
                $branch = $tenant->branches()->create($input);
                $branch->forceFill(['round_to_taka' => true])->save();
                CommercialAudit::record('branch.approved', $request->user('central'), $tenant, $branch, ['source' => 'central']);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This branch name is already registered for this restaurant.']);
        }

        return to_route('central.restaurants.show', $restaurant);
    }

    public function createStaff(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254'],
            'role' => ['sometimes', Rule::in(ModuleCatalog::ROLES)],
            'password' => StaffAccountController::PASSWORD,
        ]);
        $input['email'] = Str::lower($input['email']);
        $branchIds = $this->branchIds($request, $restaurant);
        $input['password'] = Hash::make($input['password']);

        try {
            DB::transaction(function () use ($restaurant, $input, $branchIds) {
                $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
                abort_unless($tenant->approval_status === 'approved' && ! $tenant->retired_at && $tenant->tenant_type !== 'demo', 409);
                $staff = $tenant->staff()->make(Arr::except($input, 'role'));
                $staff->forceFill(['role' => $input['role'] ?? 'cashier'])->save();
                $staff->branches()->syncWithPivotValues($branchIds, ['restaurant_id' => $tenant->id]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This staff email is already registered for this restaurant.']);
        }

        return to_route('central.restaurants.show', $restaurant);
    }

    public function updateAssignments(Request $request, Restaurant $restaurant, Staff $staff): RedirectResponse
    {
        $branchIds = $this->branchIds($request, $restaurant);

        DB::transaction(function () use ($request, $restaurant, $staff, $branchIds) {
            $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            abort_if($tenant->retired_at || $tenant->tenant_type === 'demo' || $tenant->approval_status !== 'approved', 409);
            $member = $tenant->staff()->lockForUpdate()->findOrFail($staff->id);
            $change = $member->branches()->syncWithPivotValues($branchIds, ['restaurant_id' => $tenant->id]);
            if ($change['attached'] || $change['detached']) {
                CommercialAudit::record('staff.assignments', $request->user('central'), $tenant, details: [
                    'staff_id' => $member->id, 'attached' => $change['attached'], 'detached' => $change['detached'],
                ]);
            }
        }, 3);

        return to_route('central.restaurants.show', $restaurant);
    }

    public function updateConnectionCap(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $input = $request->validate(['cap' => ['nullable', 'string', Money::INPUT]]);
        DB::transaction(function () use ($request, $restaurant, $input) {
            $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            abort_if($tenant->retired_at || $tenant->tenant_type === 'demo', 409);
            $cap = filled($input['cap'] ?? null) ? Money::minor($input['cap']) : null;
            $tenant->forceFill(['paid_connection_cap_minor' => $cap])->save();
            CommercialAudit::record('connections.cap', $request->user('central'), $tenant, details: ['cap_minor' => $cap]);
        }, 3);

        return to_route('central.restaurants.show', $restaurant)->with('status', 'Paid connection limit saved.');
    }

    public function updateRestaurantStatus(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $this->updateStatus($request, $restaurant, $restaurant);

        return to_route('central.restaurants.show', $restaurant);
    }

    public function updateBranchStatus(Request $request, Restaurant $restaurant, Branch $branch): RedirectResponse
    {
        $this->updateStatus($request, $restaurant, $branch);

        return to_route('central.restaurants.show', $restaurant);
    }

    /** Central can keep a branch out of the marketplace whatever the owner chose. */
    public function updateMarketplace(Request $request, Restaurant $restaurant, Branch $branch): RedirectResponse
    {
        $blocked = (bool) $request->validate(['blocked' => ['required', 'boolean']])['blocked'];
        $branch->forceFill(['marketplace_blocked' => $blocked])->save();

        return to_route('central.restaurants.show', $restaurant)->with('status', 'Marketplace listing '.($blocked ? 'blocked' : 'allowed').' for '.$branch->name.'.');
    }

    public function updateStaffStatus(Request $request, Restaurant $restaurant, Staff $staff): RedirectResponse
    {
        $this->updateStatus($request, $restaurant, $staff);

        return to_route('central.restaurants.show', $restaurant);
    }

    public function updateRole(Request $request, Restaurant $restaurant, Staff $staff): RedirectResponse
    {
        $input = $request->validate(['role' => ['required', Rule::in(ModuleCatalog::ROLES)]]);
        DB::transaction(function () use ($request, $restaurant, $staff, $input) {
            $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            abort_if($tenant->retired_at || $tenant->tenant_type === 'demo', 409);
            $member = $tenant->staff()->lockForUpdate()->findOrFail($staff->id);
            if ($member->role !== $input['role']) {
                $role = $member->role;
                $member->forceFill(['role' => $input['role']])->save();
                CommercialAudit::record('staff.role', $request->user('central'), $tenant, details: [
                    'staff_id' => $member->id, 'previous' => $role, 'role' => $member->role,
                ]);
            }
        }, 3);

        return to_route('central.restaurants.show', $restaurant);
    }

    private function updateStatus(Request $request, Restaurant $restaurant, Restaurant|Branch|Staff $record): void
    {
        $request->validate(['is_active' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $restaurant, $record) {
            $tenant = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $target = match (true) {
                $record instanceof Branch => $tenant->branches()->lockForUpdate()->findOrFail($record->id),
                $record instanceof Staff => $tenant->staff()->lockForUpdate()->findOrFail($record->id),
                default => $tenant,
            };
            abort_if($tenant->retired_at || $tenant->approval_status !== 'approved', 409);
            abort_if($target instanceof Branch && $target->approval_status !== 'approved', 409);

            $active = $request->boolean('is_active');
            if ($target->is_active === $active) {
                return;
            }

            $target->is_active = $active;
            $target->save();
            $kind = match (true) {
                $target instanceof Branch => 'branch',
                $target instanceof Staff => 'staff',
                default => 'restaurant',
            };
            $details = ['active' => $active];
            if ($target instanceof Staff) {
                $details['staff_id'] = $target->id;
            }
            CommercialAudit::record($kind.'.status', $request->user('central'), $tenant, $target instanceof Branch ? $target : null, $details);
        }, 3);
    }

    private function branchIds(Request $request, Restaurant $restaurant): array
    {
        $input = $request->validate([
            'branch_ids' => ['sometimes', 'array', 'list'],
            'branch_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $branchIds = $input['branch_ids'] ?? [];

        if ($restaurant->branches()->whereKey($branchIds)->count() !== count($branchIds)) {
            throw ValidationException::withMessages(['branch_ids' => 'Select branches from this restaurant.']);
        }

        return $branchIds;
    }
}
