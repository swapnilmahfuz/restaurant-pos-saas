<?php

namespace App\Support;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use Illuminate\Http\Request;
use Throwable;

/**
 * Builds the left navigation and the branch switcher for the layout.
 * Links only point at pages the signed-in member can already open; each target still enforces its own gates.
 */
final class Sidebar
{
    /** Stroke-icon paths (24x24 viewBox), one per link. */
    private const ICONS = [
        'dash' => 'M4 13h6V4H4zM14 20h6V4h-6zM4 20h6v-3H4z',
        'sale' => 'M6 6h15l-1.6 8H7.6L6 3H3M9 20h.01M18 20h.01',
        'orders' => 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
        'hist' => 'M4 4h16v16H4zM8 9h8M8 13h8M8 17h5',
        'exp' => 'M3 7h18v12H3zM3 11h18M16 15h2',
        'cash' => 'M12 3v18M7 8h7a3 3 0 0 1 0 6H8a3 3 0 0 0 0 6h9',
        'rep' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
        'daily' => 'M6 3h12v18H6zM9 8h6M9 12h6M9 16h4',
        'menu' => 'M5 4h14v16H5zM9 8h6M9 12h6M9 16h4',
        'set' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19 12l2-1-2-4-2 1a7 7 0 0 0-2-1l-.5-2h-4L10 7a7 7 0 0 0-2 1L6 7 4 11l2 1a7 7 0 0 0 0 2l-2 1 2 4 2-1a7 7 0 0 0 2 1l.5 2h4l.5-2a7 7 0 0 0 2-1l2 1 2-4-2-1a7 7 0 0 0 0-2z',
        'users' => 'M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6zM9 12l2 2 4-4',
        'modules' => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
        'crm' => 'M16 19v-1a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v1M10 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM20 19v-1a3 3 0 0 0-2-2.8',
        'tables' => 'M4 10h16M6 10v9M18 10v9M3 10l1-5h16l1 5',
        'reservations' => 'M5 5h14v15H5zM5 10h14M9 3v4M15 3v4',
        'inventory' => 'M3 7l9-4 9 4-9 4zM3 7v10l9 4 9-4V7M12 11v10',
        'procurement' => 'M3 5h2l2 10h11l2-7H7M9 20h.01M17 20h.01',
        'payroll' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0',
        'operations' => 'M13 2L4 14h7l-1 8 9-12h-7z',
        'receipts' => 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6',
        'kitchen' => 'M6 3v8a2 2 0 0 0 2 2v8M10 3v8M18 3c-2 2-3 5-3 8h3v10',
        'building' => 'M4 21V8l8-5 8 5v13M9 21v-6h6v6',
    ];

    public static function build(Request $request): array
    {
        if ($request->user('central')) {
            return [
                'title' => 'Stonebox',
                'subtitle' => 'Platform control',
                'groups' => [
                    ['heading' => 'Platform', 'items' => [
                        self::item($request, 'Restaurants', route('central.home'), 'building', ['central.home', 'central.restaurants.*']),
                        self::item($request, 'Platform modules', route('central.modules.index'), 'modules', ['central.modules.*']),
                        self::item($request, 'Demo requests', route('central.demo-requests'), 'crm', ['central.demo-requests*']),
                        self::item($request, 'New trial', route('central.trials.new'), 'orders', ['central.trials.*']),
                    ]],
                    ['heading' => 'Setup & control', 'items' => [
                        self::item($request, 'Settings', route('central.settings'), 'set', ['central.settings*']),
                    ]],
                ],
                'modules' => null, 'branches' => [], 'combined' => null, 'current' => null,
                'user' => 'Super admin',
                'role' => 'Central account',
            ];
        }

        $staff = $request->user('staff');
        if (! $staff) {
            return [];
        }

        $role = $staff->role;
        $branchId = $request->route('branch');
        $branchId = is_scalar($branchId) ? (string) $branchId : null;
        $active = $staff->activeBranches()->orderBy('name')->get();
        $branch = $branchId ? $active->firstWhere('id', (int) $branchId) : null;

        $groups = [['heading' => 'Workspace', 'items' => [self::item($request, 'Branches', route('staff.home'), 'building', ['staff.home'])]]];
        $modules = null;

        if ($branch) {
            $licensed = app(ModuleAccess::class)->forBranch($staff, $branch->id);
            $has = fn (string $code) => $licensed->contains('code', $code);
            $reports = $has('reports') && $has('pos') ? self::counter(fn () => Counter::reports($staff, (string) $branch->id)) : null;
            $pos = $has('pos') && in_array($role, Counter::ROLES, true);
            $kitchen = $has('kitchen') && in_array($role, ['owner', 'manager', 'cashier', 'chef'], true);
            $monthly = $request->routeIs('staff.reports.dashboard') && $request->query('range') === 'month';

            $work = [];
            if ($reports?->can('reports.view')) {
                $work[] = self::item($request, 'Dashboard', route('staff.reports.dashboard', [$branch, 'range' => 'today']), 'dash', [], null, $request->routeIs('staff.reports.dashboard') && ! $monthly && ! $request->query('from'));
            }
            if ($pos && ! Device::isPhone($request)) {
                $work[] = self::item($request, 'New sale', route('staff.pos.counter', $branch), 'sale', ['staff.pos.counter']);
            }
            if ($kitchen) {
                $work[] = self::item($request, 'Active orders', route('staff.kitchen.index', $branch), 'orders', ['staff.kitchen.*']);
            } elseif ($pos) {
                $work[] = self::item($request, 'Active orders', route('staff.pos.ready', $branch), 'orders', ['staff.pos.ready']);
            }
            if ($pos) {
                $work[] = self::item($request, 'Order history', route('staff.pos.history', $branch), 'hist', ['staff.pos.history', 'staff.pos.bill']);
            }
            if ($reports?->can('reports.view')) {
                $work[] = self::item($request, 'Expenses', route('staff.reports.expenses', $branch), 'exp', ['staff.reports.expenses']);
            }
            if ($reports?->can('reports.cash')) {
                $work[] = self::item($request, 'Cash checking', route('staff.reports.cash', $branch), 'cash', ['staff.reports.cash*']);
                $work[] = self::item($request, 'Daily reports', route('staff.reports.daily', $branch), 'daily', ['staff.reports.daily*']);
            }
            if ($reports?->can('reports.view')) {
                $work[] = self::item($request, 'Reports', route('staff.reports.dashboard', [$branch, 'range' => 'month']), 'rep', ['staff.reports.pnl', 'staff.reports.export', 'staff.reports.download'], null, $monthly);
            }
            $groups = [['heading' => 'Workspace', 'items' => $work ?: [self::item($request, $branch->name, route('staff.branches.show', $branch), 'building', ['staff.branches.show'])]]];

            $setup = [];
            $manager = $pos ? self::counter(fn () => Counter::open($staff, (string) $branch->id)) : null;
            if ($manager && $manager->manages() && ($manager->can('pos.menu') || $role === 'owner')) {
                $menu = self::item($request, 'Menu management', route('staff.pos.items', $branch), 'menu', [], null, $request->routeIs('staff.pos.items', 'staff.pos.manage'));
                $menu['children'] = [
                    self::item($request, 'Food items', route('staff.pos.items', $branch), 'orders', ['staff.pos.items']),
                    self::item($request, 'Categories', route('staff.pos.manage', $branch).'#categories', 'menu', [], null, false),
                    self::item($request, 'Tax rates', route('staff.pos.manage', $branch).'#taxes', 'rep', [], null, false),
                ];
                $setup[] = $menu;
                $setup[] = self::item($request, 'Printing and settings', route('staff.pos.manage', $branch).'#settings', 'set', [], null, false);
            }
            if ($role === 'owner') {
                $setup[] = self::item($request, 'Users and access', route('staff.team'), 'users', ['staff.team*']);
            }
            $setup[] = self::item($request, 'My password', route('staff.password'), 'users', ['staff.password*']);
            $groups[] = ['heading' => 'Setup & control', 'items' => $setup];

            $items = [];
            foreach ($licensed as $module) {
                $url = match (true) {
                    in_array($module->code, ['pos', 'reports', 'kitchen'], true) => null,
                    $module->code === 'crm' && in_array($role, ['owner', 'manager', 'cashier'], true) && $has('pos') => route('staff.crm.index', $branch),
                    $module->code === 'inventory' && in_array($role, ['owner', 'manager', 'chef', 'procurement'], true) => route('staff.inventory.index', $branch),
                    $module->code === 'procurement' && in_array($role, ['owner', 'manager', 'procurement'], true) => route('staff.procurement.index', $branch),
                    $module->code === 'payroll' && in_array($role, ['owner', 'manager', 'hr'], true) => route('staff.payroll.index', $branch),
                    $module->code === 'operations' && $role === 'owner' => route('staff.integrations.index', $branch),
                    $module->code === 'reservations' && in_array($role, [...Counter::ROLES, 'waiter'], true) && $has('pos') => route('staff.reservations.index', $branch),
                    $module->code === 'tables' && in_array($role, [...Counter::ROLES, 'waiter'], true) && $has('pos') => route('staff.tables.index', $branch),
                    in_array($module->code, ['crm', 'inventory', 'procurement', 'payroll', 'operations', 'reservations', 'tables'], true) => null,
                    default => route('staff.branches.module', [$branch, $module->code]),
                };
                if ($url) {
                    $items[] = self::item($request, $module->name, $url, isset(self::ICONS[$module->code]) ? $module->code : 'modules', [], $url);
                }
            }
            if ($items) {
                $modules = ['label' => 'All modules', 'icon' => self::ICONS['modules'], 'items' => $items, 'open' => collect($items)->contains('active', true)];
            }
        } else {
            $groups[] = ['heading' => 'Setup & control', 'items' => array_values(array_filter([
                $role === 'owner' ? self::item($request, 'Users and access', route('staff.team'), 'users', ['staff.team*']) : null,
                self::item($request, 'My password', route('staff.password'), 'users', ['staff.password*']),
            ]))];
        }

        return [
            'title' => $staff->restaurant->name,
            'subtitle' => $branch?->name ?? 'All branches',
            'groups' => $groups,
            'modules' => $modules,
            'branches' => self::branches($request, $active, $branch),
            'combined' => $role === 'owner' && $active->count() > 1 && $branch
                ? ['url' => route('staff.reports.dashboard', [$branch, 'all' => 1, 'range' => 'today']), 'active' => $request->routeIs('staff.reports.*') && $request->boolean('all')]
                : null,
            'current' => $request->routeIs('staff.reports.*') && $request->boolean('all') ? 'All branches' : ($branch?->name ?? 'Select branch'),
            'user' => $staff->name ?? $staff->email,
            'role' => ucfirst($role).' account',
        ];
    }

    private static function branches(Request $request, $active, $branch): array
    {
        if ($active->isEmpty()) {
            return [];
        }
        $route = $request->route();
        $name = $route?->getName();
        $onlyBranch = $branch && $route && array_keys($route->parameters()) === ['branch'] && $request->isMethod('GET');

        return $active->map(function ($other) use ($onlyBranch, $name, $branch, $request) {
            $url = $onlyBranch && $name ? route($name, array_merge($request->query(), ['branch' => $other->id])) : route('staff.branches.show', $other);

            return ['name' => $other->name, 'url' => $url, 'current' => $other->id === $branch?->id && ! ($request->routeIs('staff.reports.*') && $request->boolean('all'))];
        })->all();
    }

    private static function counter(callable $make): ?Counter
    {
        try {
            return $make();
        } catch (Throwable) {
            return null;
        }
    }

    private static function item(Request $request, string $label, string $url, ?string $icon, array $routes = [], ?string $exact = null, ?bool $active = null): array
    {
        $active ??= $exact !== null
            ? rtrim($request->url(), '/') === rtrim($exact, '/') || str_starts_with($request->url(), rtrim($exact, '/').'/')
            : $request->routeIs(...$routes);

        return ['label' => $label, 'url' => $url, 'active' => $active, 'icon' => self::ICONS[$icon] ?? self::ICONS['modules']];
    }
}
