<?php

namespace App\Domain\Pos;

/**
 * Action-level counter permissions (decision D7). Owners always hold every permission. For other roles the owner can
 * switch each action on or off per restaurant; a role without a saved choice gets the default below.
 * Editing existing products and changing branch billing settings stay owner-only and are not configurable.
 */
final class Permissions
{
    public const ACTIONS = [
        'pos.discount' => 'Give discounts',
        'pos.charges' => 'Add VAT, SD or service charge amounts',
        'pos.cancel' => 'Cancel unpaid orders',
        'pos.complimentary' => 'Give complimentary (free) items',
        'pos.void' => 'Void unpaid bills',
        'pos.refund' => 'Record full refunds',
        'pos.menu' => 'Add categories and products, set branch availability and prices',
        'pos.settle' => 'Take payment and settle bills',
        'tables.manage' => 'Define tables, print QR codes, switch guest ordering on or off',
        'tables.requests' => 'Accept or reject guest QR order requests',
        'tables.visits' => 'Open and close table visits, assign waiters',
        'tables.order' => 'Take orders on table visits',
        'reports.view' => 'See the sales dashboard, expenses and profit and loss',
        'reports.expenses' => 'Record expenses',
        'reports.cash' => 'Prepare and close the daily cash count',
        'reports.export' => 'Download Excel reports',
        'crm.capture' => 'Ask for and save a customer name and phone (optional for the guest)',
        'crm.view' => 'See customers, visits and spending',
        'crm.manage' => 'Correct customer details and change marketing consent',
        'crm.export' => 'Download the customer list (contains phone numbers)',
        'reservations.view' => 'See reservations and advances',
        'reservations.manage' => 'Create, change, confirm, seat and cancel reservations',
        'reservations.advance' => 'Take reservation advance payments',
        'reservations.refund' => 'Refund or keep (forfeit) reservation advances',
        'inventory.view' => 'See ingredients, recipes, stock and the stock ledger',
        'inventory.ingredients' => 'Add ingredients and change their costs',
        'inventory.recipes' => 'Draft recipe versions and submit them for approval',
        'inventory.approve' => 'Approve or reject recipe versions',
        'inventory.receive' => 'Record stock received from suppliers',
        'inventory.adjust' => 'Record waste and stock count corrections',
        'inventory.export' => 'Download stock and recipe cost reports',
        'procurement.view' => 'See suppliers, forecasts, requisitions, orders and transfers',
        'procurement.suppliers' => 'Manage suppliers, supplier prices, lead times and safety buffers',
        'procurement.request' => 'Create and submit requisitions and purchase order drafts',
        'procurement.approve' => 'Approve requisitions and place purchase orders',
        'procurement.place' => 'Place purchase orders with suppliers and cancel them',
        'procurement.receive' => 'Receive goods against purchase orders',
        'procurement.pay' => 'Record supplier payments',
        'procurement.transfer' => 'Send and receive stock transfers between branches',
        'procurement.order' => 'Order ingredients for the kitchen (chef ordering) and see live stock',
        'procurement.demand' => 'Add promotions, seasons and weather notes that change the forecast',
        'payroll.view' => 'See employees, roster, attendance, leave and advances',
        'payroll.salary' => 'See and set salaries and see payroll amounts',
        'payroll.employees' => 'Add employees and change their profiles, branches and holidays',
        'payroll.roster' => 'Plan shifts and the roster',
        'payroll.attendance' => 'Record and correct attendance',
        'payroll.leave' => 'Record and decide leave',
        'payroll.advances' => 'Give salary advances',
        'payroll.run' => 'Prepare payroll previews and finalise approved payroll',
        'payroll.pay' => 'Record salary payments',
        'payroll.export' => 'Download payroll and attendance reports and payslips',
        'delivery.requests' => 'Accept or decline home delivery requests, release orders to riders and record received payment (payment also needs the payment permission)',
        'delivery.manage' => 'Switch home delivery on or off, set its link, delivery charge and opening hours',
        'orders.deliver' => 'Mark ready items as served (waiters: only their own tables)',
    ];

    /** Roles whose permissions the owner can change. */
    public const ROLES = ['manager', 'cashier', 'waiter'];

    /** A waiter has no settlement authority unless the owner grants pos.settle (decision from the handover, E4). */
    public const DEFAULTS = [
        'manager' => ['pos.complimentary', 'pos.discount', 'pos.charges', 'pos.cancel', 'pos.void', 'pos.refund', 'pos.menu', 'pos.settle', 'tables.manage', 'tables.requests', 'tables.visits', 'tables.order', 'orders.deliver', 'reports.view', 'reports.expenses', 'reports.cash', 'reports.export', 'delivery.requests', 'delivery.manage', 'crm.capture', 'crm.view', 'crm.manage', 'reservations.view', 'reservations.manage', 'reservations.advance', 'reservations.refund', 'inventory.view', 'inventory.ingredients', 'inventory.recipes', 'inventory.approve', 'inventory.receive', 'inventory.adjust', 'inventory.export', 'procurement.view', 'procurement.suppliers', 'procurement.request', 'procurement.approve', 'procurement.place', 'procurement.receive', 'procurement.pay', 'procurement.transfer', 'procurement.demand', 'procurement.order', 'payroll.view', 'payroll.roster', 'payroll.attendance', 'payroll.leave'],
        'cashier' => ['pos.complimentary', 'pos.discount', 'pos.settle', 'delivery.requests', 'tables.requests', 'tables.visits', 'tables.order', 'orders.deliver', 'crm.capture', 'reservations.view', 'reservations.manage', 'reservations.advance'],
        'waiter' => ['pos.complimentary', 'tables.order', 'orders.deliver', 'crm.capture', 'reservations.view'],
        'hr' => ['payroll.view', 'payroll.salary', 'payroll.employees', 'payroll.roster', 'payroll.attendance', 'payroll.leave', 'payroll.advances', 'payroll.run', 'payroll.pay', 'payroll.export'],
        // chefs, procurement and HR staff are not configurable roles (yet); these are fixed defaults
        'chef' => ['inventory.view', 'inventory.recipes', 'inventory.adjust', 'procurement.order'],
        'procurement' => ['inventory.view', 'inventory.ingredients', 'inventory.receive', 'procurement.view', 'procurement.suppliers', 'procurement.request', 'procurement.place', 'procurement.order', 'procurement.receive', 'procurement.transfer', 'procurement.demand'],
    ];

    public static function default(string $role, string $permission): bool
    {
        return $role === 'owner' || in_array($permission, self::DEFAULTS[$role] ?? [], true);
    }
}
