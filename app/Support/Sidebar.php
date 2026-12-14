<?php

namespace App\Support;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use Illuminate\Http\Request;

/**
 * Builds the left navigation for the layout. Links only point at pages the
 * signed-in member can already open; each target still enforces its own gates.
 */
final class Sidebar
{
    public static function build(Request $request): array
    {
        if ($request->user('central')) {
            return [
                'title' => 'Stonebox',
                'subtitle' => 'Platform control',
                'groups' => [
                    ['heading' => 'Platform', 'items' => [
                        self::item($request, 'Restaurants', route('central.home'), ['central.home', 'central.restaurants.*']),
                        self::item($request, 'Platform modules', route('central.modules.index'), ['central.modules.*']),
                        self::item($request, 'New trial', route('central.trials.new'), ['central.trials.*']),
                    ]],
                    ['heading' => 'Setup & control', 'items' => [
                        self::item($request, 'Settings', route('central.settings'), ['central.settings*']),
                    ]],
                ],
                'user' => 'Super admin',
                'role' => 'Central account',
            ];
        }

        $staff = $request->user('staff');
        if (! $staff) {
            return [];
        }

        $role = $staff->role;
        $groups = [['heading' => 'Workspace', 'items' => [
            self::item($request, 'Branches', route('staff.home'), ['staff.home']),
        ]]];

        $branchId = $request->route('branch');
        $branchId = is_scalar($branchId) ? (string) $branchId : null;
        $branch = $branchId ? $staff->activeBranches()->find($branchId) : null;
        if ($branch) {
            $modules = app(ModuleAccess::class)->forBranch($staff, $branch->id);
            $has = fn (string $code) => $modules->contains('code', $code);
            $posRoles = Counter::ROLES;
            $items = [self::item($request, $branch->name, route('staff.branches.show', $branch), ['staff.branches.show'])];
            foreach ($modules as $module) {
                $url = match (true) {
                    $module->code === 'pos' && in_array($role, $posRoles, true) => route('staff.pos.counter', $branch),
                    $module->code === 'kitchen' && in_array($role, ['owner', 'manager', 'cashier', 'chef'], true) => route('staff.kitchen.index', $branch),
                    $module->code === 'reports' && in_array($role, ['owner', 'manager'], true) && $has('pos') => route('staff.reports.dashboard', $branch),
                    $module->code === 'crm' && in_array($role, ['owner', 'manager', 'cashier'], true) && $has('pos') => route('staff.crm.index', $branch),
                    $module->code === 'inventory' && in_array($role, ['owner', 'manager', 'chef', 'procurement'], true) => route('staff.inventory.index', $branch),
                    $module->code === 'procurement' && in_array($role, ['owner', 'manager', 'procurement'], true) => route('staff.procurement.index', $branch),
                    $module->code === 'payroll' && in_array($role, ['owner', 'manager', 'hr'], true) => route('staff.payroll.index', $branch),
                    $module->code === 'operations' && $role === 'owner' => route('staff.integrations.index', $branch),
                    $module->code === 'reservations' && in_array($role, [...$posRoles, 'waiter'], true) && $has('pos') => route('staff.reservations.index', $branch),
                    $module->code === 'tables' && in_array($role, [...$posRoles, 'waiter'], true) && $has('pos') => route('staff.tables.index', $branch),
                    default => route('staff.branches.module', [$branch, $module->code]),
                };
                $items[] = self::item($request, $module->name, $url, [], $url);
            }
            $groups[0]['items'] = array_merge($groups[0]['items'], $items);
        }

        $setup = [self::item($request, 'My password', route('staff.password'), ['staff.password*'])];
        if ($role === 'owner') {
            array_unshift($setup, self::item($request, 'Team', route('staff.team'), ['staff.team*']));
        }
        $groups[] = ['heading' => 'Setup & control', 'items' => $setup];

        return [
            'title' => $staff->restaurant->name,
            'subtitle' => $branch?->name ?? 'All branches',
            'groups' => $groups,
            'user' => $staff->name ?? $staff->email,
            'role' => ucfirst($role).' account',
        ];
    }

    private static function item(Request $request, string $label, string $url, array $routes, ?string $exact = null): array
    {
        $active = $exact !== null
            ? rtrim($request->url(), '/') === rtrim($exact, '/') || str_starts_with($request->url(), rtrim($exact, '/').'/')
            : $request->routeIs(...$routes);

        return ['label' => $label, 'url' => $url, 'active' => $active, 'initial' => mb_strtoupper(mb_substr($label, 0, 1))];
    }
}
