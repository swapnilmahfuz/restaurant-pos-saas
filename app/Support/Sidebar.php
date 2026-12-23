<?php

namespace App\Support;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Delivery\Delivery;
use App\Domain\Pos\Counter;
use App\Domain\Tables\Floor;
use App\Models\Staff;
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
        'delivery' => 'M3 17h2a2 2 0 1 0 4 0h6a2 2 0 1 0 4 0h1v-5l-3-4h-4v9M3 7h9v10M6 17h.01M18 17h.01',
        'building' => 'M4 21V8l8-5 8 5v13M9 21v-6h6v6',
    ];

    /** One counter check per menu build: the Service, Menu and Cash groups all need the same one. */
    private static array $posCounters = [];

    private static function posCounter(Staff $staff, string $branch): ?Counter
    {
        return self::$posCounters[$staff->id.':'.$branch] ??= self::counter(fn () => Counter::open($staff, $branch));
    }

    public static function build(Request $request): array
    {
        self::$posCounters = [];
        if ($request->user('central')) {
            return [
                'title' => 'Stonebox',
                'subtitle' => 'Platform control',
                'groups' => [
                    ['heading' => 'Workspace', 'items' => [
                        self::item($request, 'Overview', route('central.home'), 'dash', ['central.home']),
                        self::item($request, 'Restaurants', route('central.restaurants.index'), 'building', ['central.restaurants.*']),
                        self::item($request, 'Inbox', route('central.inbox'), 'crm', ['central.inbox', 'central.demo-requests*']),
                    ]],
                    ['heading' => 'Create', 'items' => [
                        self::item($request, 'New trial', route('central.trials.new'), 'orders', ['central.trials.*']),
                    ]],
                    ['heading' => 'Platform', 'items' => [
                        self::item($request, 'Modules', route('central.modules.index'), 'modules', ['central.modules.*']),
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
        $alerts = null;
        $deliverySwitch = null;

        if ($branch) {
            $licensed = app(ModuleAccess::class)->forBranch($staff, $branch->id);
            $has = fn (string $code) => $licensed->contains('code', $code);
            $reports = $has('reports') && $has('pos') ? self::counter(fn () => Counter::reports($staff, (string) $branch->id)) : null;
            $pos = $has('pos') && in_array($role, Counter::ROLES, true);
            $kitchen = $has('kitchen') && in_array($role, ['owner', 'manager', 'cashier', 'chef'], true);
            $monthly = $request->routeIs('staff.reports.dashboard') && $request->query('range') === 'month';

            $grp = function (string $label, string $icon, array $children, array $routes = []) use ($request): ?array {
                $children = array_values(array_filter($children));
                if ($children === []) {
                    return null;
                }
                $group = self::item($request, $label, $children[0]['url'], $icon, [], null, collect($children)->contains('active', true));
                $group['children'] = $children;

                return $group;
            };
            $tablesCounter = $has('tables') && $has('pos') && in_array($role, [...Counter::ROLES, 'waiter'], true) ? self::counter(fn () => Counter::tables($staff, (string) $branch->id)) : null;
            $inCrew = in_array($role, ['owner', 'manager', 'cashier'], true);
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
            $historyOpen = $request->routeIs('staff.pos.history') && $request->query('status') === 'open';
            if ($pos) {
                $work[] = self::item($request, 'Order history', route('staff.pos.history', $branch), 'hist', ['staff.pos.history', 'staff.pos.bill'], null, $request->routeIs('staff.pos.history', 'staff.pos.bill') && ! $historyOpen);
            }
            $delivery = $has('delivery') && $pos ? self::counter(fn () => Counter::open($staff, (string) $branch->id, 'delivery')) : null;
            if ($delivery) {
                $item = self::item($request, 'Home delivery', route('staff.delivery.index', $branch), 'delivery', ['staff.delivery.*']);
                if ($delivery->can('delivery.requests')) {
                    $waiting = Delivery::pending($delivery);
                    $alerts = ['delivery' => route('staff.delivery.alerts', $branch)];
                    $item['label'] .= $waiting > 0 ? ' ('.$waiting.')' : '';
                }
                $work[] = $item;
                $deliverySwitch = $delivery->can('delivery.manage') ? ['on' => (bool) $branch->delivery_switch, 'url' => route('staff.delivery.switch', $branch)] : ['on' => (bool) $branch->delivery_switch, 'url' => null];
            }
            if ($reports?->can('reports.view')) {
                $work[] = self::item($request, 'Expenses', route('staff.reports.expenses', $branch), 'exp', ['staff.reports.expenses']);
            }
            if ($pos) {
                $counter = self::posCounter($staff, (string) $branch->id);
                $work[] = $grp('Service', 'sale', [
                    $branch->pos_billing_mode === 'pay_later' ? self::item($request, 'Unpaid bills', route('staff.pos.history', [$branch, 'status' => 'open']), 'orders', [], null, $historyOpen) : null,
                    $counter?->can('orders.deliver') ? self::item($request, 'Ready to serve', route('staff.pos.ready', $branch), 'orders', ['staff.pos.ready']) : null,
                    $role === 'owner' ? self::item($request, 'Complimentary items', route('staff.pos.complimentary', $branch), 'hist', ['staff.pos.complimentary']) : null,
                ]);
            }
            if ($tablesCounter?->can('tables.requests')) {
                $alerts = ($alerts ?? []) + ['url' => route('staff.tables.alerts', $branch)];
            }
            if ($tablesCounter) {
                $pending = $request->routeIs('staff.tables.*') && $tablesCounter->can('tables.requests') ? Floor::pendingCount($tablesCounter) : null;
                $requests = $tablesCounter->can('tables.requests') ? self::item($request, 'Guest requests', route('staff.tables.requests', $branch), 'orders', ['staff.tables.requests']) : null;
                if ($requests && $pending !== null) {
                    $requests['badge'] = ['count' => $pending, 'url' => route('staff.tables.pending', $branch)];
                }
                $work[] = $grp('Tables', 'tables', [self::item($request, 'Tables', route('staff.tables.index', $branch), 'tables', ['staff.tables.index', 'staff.tables.pdf*', 'staff.tables.png']), $requests]);
            }
            if ($has('reservations') && $has('pos') && in_array($role, [...Counter::ROLES, 'waiter'], true)) {
                $work[] = self::item($request, 'Reservations', route('staff.reservations.index', $branch), 'reservations', ['staff.reservations.*']);
            }
            if ($has('crm') && $has('pos') && $inCrew) {
                $work[] = self::item($request, 'Customers', route('staff.crm.index', $branch), 'crm', ['staff.crm.*']);
            }
            $manager = $pos ? self::posCounter($staff, (string) $branch->id) : null;
            if ($manager && $manager->manages() && ($manager->can('pos.menu') || $role === 'owner')) {
                $menu = self::item($request, 'Menu management', route('staff.pos.items', $branch), 'menu', [], null, $request->routeIs('staff.pos.items', 'staff.pos.bulk*'));
                $menu['children'] = array_values(array_filter([
                    self::item($request, 'Food items', route('staff.pos.items', $branch), 'orders', ['staff.pos.items']),
                    $role === 'owner' ? self::item($request, 'Bulk menu upload', route('staff.pos.bulk', $branch), 'orders', ['staff.pos.bulk*']) : null,
                ]));
                $work[] = $menu;
            }
            if ($reports?->can('reports.cash')) {
                $work[] = $grp('Cash checking', 'cash', [
                    self::item($request, 'Check cash', route('staff.reports.cash', $branch), 'cash', ['staff.reports.cash*']),
                    self::item($request, 'Daily reports', route('staff.reports.daily', $branch), 'daily', ['staff.reports.daily*']),
                    self::item($request, 'Daily due list', route('staff.reports.due', $branch), 'exp', ['staff.reports.due']),
                ]);
            }
            if ($reports?->can('reports.view')) {
                $work[] = $grp('Reports', 'rep', [
                    self::item($request, 'Sales report', route('staff.reports.dashboard', [$branch, 'range' => 'month']), 'rep', [], null, $monthly),
                    self::item($request, 'Profit and loss', route('staff.reports.pnl', $branch), 'rep', ['staff.reports.pnl']),
                    $reports->can('reports.export') ? self::item($request, 'Excel reports', route('staff.reports.export', $branch), 'rep', ['staff.reports.export', 'staff.reports.download']) : null,
                ]);
            } elseif ($reports?->can('reports.export')) {
                $work[] = self::item($request, 'Excel reports', route('staff.reports.export', $branch), 'rep', ['staff.reports.export', 'staff.reports.download']);
            }
            if ($has('inventory') && in_array($role, ['owner', 'manager', 'chef', 'procurement'], true)) {
                $work[] = $grp('Inventory', 'inventory', [
                    self::item($request, 'Stock', route('staff.inventory.index', $branch), 'inventory', ['staff.inventory.index', 'staff.inventory.export']),
                    self::item($request, 'Ingredients', route('staff.inventory.ingredients', $branch), 'inventory', ['staff.inventory.ingredients']),
                    self::item($request, 'Recipes', route('staff.inventory.recipes', $branch), 'inventory', ['staff.inventory.recipe*']),
                    self::item($request, 'Ledger', route('staff.inventory.ledger', $branch), 'inventory', ['staff.inventory.ledger']),
                ]);
            }
            if ($has('procurement') && in_array($role, ['owner', 'manager', 'procurement', 'chef'], true)) {
                $buying = self::counter(fn () => Counter::procurement($staff, (string) $branch->id));
                $work[] = $grp('Supply chain', 'procurement', $role === 'chef' ? [
                    $buying?->can('procurement.order') ? self::item($request, 'Order ingredients', route('staff.procurement.store', $branch), 'procurement', ['staff.procurement.store*']) : null,
                ] : [
                    $buying?->can('procurement.request') ? self::item($request, 'Supply desk', route('staff.procurement.desk', $branch), 'procurement', ['staff.procurement.desk*']) : null,
                    $buying?->can('procurement.order') ? self::item($request, 'Order ingredients', route('staff.procurement.store', $branch), 'procurement', ['staff.procurement.store*']) : null,
                    self::item($request, 'Reorder', route('staff.procurement.index', $branch), 'procurement', ['staff.procurement.index']),
                    self::item($request, 'Suppliers', route('staff.procurement.suppliers', $branch), 'procurement', ['staff.procurement.supplier', 'staff.procurement.suppliers*', 'staff.procurement.items*']),
                    self::item($request, 'Supplier days', route('staff.procurement.plan', $branch), 'procurement', ['staff.procurement.plan*']),
                    self::item($request, 'Requisitions', route('staff.procurement.requisitions', $branch), 'procurement', ['staff.procurement.requisition*']),
                    self::item($request, 'Orders', route('staff.procurement.orders', $branch), 'procurement', ['staff.procurement.order*']),
                    self::item($request, 'Transfers', route('staff.procurement.transfers', $branch), 'procurement', ['staff.procurement.transfer*']),
                    self::item($request, 'Demand notes', route('staff.procurement.demand', $branch), 'procurement', ['staff.procurement.demand']),
                ]);
            }
            if ($has('payroll') && in_array($role, ['owner', 'manager', 'hr'], true)) {
                $hr = self::counter(fn () => Counter::payroll($staff, (string) $branch->id));
                $work[] = $grp('HR', 'payroll', [
                    self::item($request, 'Employees', route('staff.payroll.index', $branch), 'payroll', ['staff.payroll.index', 'staff.payroll.employee*', 'staff.payroll.export', 'staff.payroll.bulk*']),
                    self::item($request, 'Holidays and leave', route('staff.payroll.leaves', $branch), 'payroll', ['staff.payroll.leaves']),
                    $hr?->can('payroll.advances') ? self::item($request, 'Advances', route('staff.payroll.advances', $branch), 'payroll', ['staff.payroll.advances*']) : null,
                    $hr?->can('payroll.run') ? self::item($request, 'Salary sheet', route('staff.payroll.runs', $branch), 'payroll', ['staff.payroll.run*', 'staff.payroll.payslip*']) : null,
                    $role === 'owner' ? self::item($request, 'HR settings', route('staff.payroll.settings', $branch), 'payroll', ['staff.payroll.settings*', 'staff.payroll.lock']) : null,
                ]);
                $work[] = $grp('Attendance', 'payroll', [
                    self::item($request, 'Mark attendance', route('staff.payroll.attendance.day', $branch), 'payroll', ['staff.payroll.attendance.day']),
                    self::item($request, 'Attendance report', route('staff.payroll.attendance.report', $branch), 'payroll', ['staff.payroll.attendance.report']),
                    self::item($request, 'Roster and shifts', route('staff.payroll.roster', $branch), 'payroll', ['staff.payroll.roster']),
                    $role === 'owner' ? self::item($request, 'Settings', route('staff.payroll.attendance.settings', $branch), 'payroll', ['staff.payroll.attendance.settings*']) : null,
                ]);
            }
            if ($has('operations') && $role === 'owner') {
                $work[] = $grp('Integrations', 'operations', [
                    self::item($request, 'Connections', route('staff.integrations.index', $branch), 'operations', ['staff.integrations.index', 'staff.integrations.show']),
                    self::item($request, 'All branches', route('staff.integrations.consolidated', $branch), 'building', ['staff.integrations.consolidated']),
                ]);
            }
            $work = array_values(array_filter($work));
            $groups = [['heading' => 'Workspace', 'items' => $work ?: [self::item($request, $branch->name, route('staff.branches.show', $branch), 'building', ['staff.branches.show'])]]];

            $setup = [];
            $manager = $pos ? self::posCounter($staff, (string) $branch->id) : null;
            if ($manager && $manager->manages() && $role === 'owner') {
                $setup[] = self::item($request, 'Printing', route('staff.pos.printing', $branch), 'set', ['staff.pos.printing']);
                $setup[] = $grp('Settings', 'set', [
                    self::item($request, 'Billing', route('staff.pos.billing', $branch), 'set', ['staff.pos.billing', 'staff.pos.manage']),
                    self::item($request, 'Tax rates', route('staff.pos.tax-rates', $branch), 'rep', ['staff.pos.tax-rates']),
                    self::item($request, 'Void PIN', route('staff.pos.void-pin', $branch), 'set', ['staff.pos.void-pin']),
                    self::item($request, 'Others', route('staff.pos.others', $branch), 'set', ['staff.pos.others']),
                ]);
            }
            if ($role === 'owner') {
                $setup[] = $grp('Users and access', 'users', array_filter([
                    self::item($request, 'Team members', route('staff.team'), 'users', ['staff.team*']),
                    $manager ? self::item($request, 'Who may do what', route('staff.pos.access', $branch), 'users', ['staff.pos.access']) : null,
                ]));
            }
            $setup = array_values(array_filter($setup));
            $setup[] = self::item($request, 'My settings', route('staff.password'), 'users', ['staff.password*']);
            $groups[] = ['heading' => 'Setup & control', 'items' => $setup];

            $items = [];
            foreach ($licensed as $module) {
                $url = match (true) {
                    in_array($module->code, ['pos', 'reports', 'kitchen'], true) => null,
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
                self::item($request, 'My settings', route('staff.password'), 'users', ['staff.password*']),
            ]))];
        }

        return [
            'title' => $staff->restaurant->name,
            'accent' => BrandColors::valid($staff->restaurant->brand_color ?? null),
            'brands' => self::brands($request, $staff),
            'subtitle' => $branch?->name ?? 'All branches',
            'groups' => $groups,
            'modules' => $modules,
            'alerts' => $alerts,
            'deliverySwitch' => $deliverySwitch,
            'branches' => self::branches($request, $active, $branch),
            'combined' => $role === 'owner' && $active->count() > 1 && $branch
                ? ['url' => route('staff.reports.dashboard', [$branch, 'all' => 1, 'range' => 'today']), 'active' => $request->routeIs('staff.reports.*') && $request->boolean('all')]
                : null,
            'current' => $request->routeIs('staff.reports.*') && $request->boolean('all') ? 'All branches' : ($branch?->name ?? 'Select branch'),
            'user' => $staff->name ?? $staff->email,
            'role' => ($role === 'procurement' ? 'Supply Chain Manager' : ucfirst($role).' account'),
        ];
    }

    /** The brands this person was verified for at sign-in (more than one only when the same ID and password exist in several). */
    private static function brands(Request $request, $staff): array
    {
        $ids = array_map('intval', (array) $request->session()->get('brand_ids', []));
        if (count($ids) < 2) {
            return [];
        }

        return Staff::query()->whereIn('id', $ids)->where('is_active', true)
            ->whereHas('restaurant', fn ($restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())
            ->with('restaurant:id,name,brand_color')->get()
            ->map(fn (Staff $other) => ['staff' => $other->id, 'name' => $other->restaurant->name, 'accent' => BrandColors::valid($other->restaurant->brand_color), 'current' => $other->id === $staff->id])
            ->sortBy('name')->values()->all();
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
