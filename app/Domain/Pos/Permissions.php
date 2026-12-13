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
        'pos.void' => 'Void unpaid bills',
        'pos.refund' => 'Record full refunds',
        'pos.menu' => 'Add categories and products, set branch availability and prices',
    ];

    /** Roles whose permissions the owner can change. */
    public const ROLES = ['manager', 'cashier'];

    public const DEFAULTS = [
        'manager' => ['pos.discount', 'pos.charges', 'pos.cancel', 'pos.void', 'pos.refund', 'pos.menu'],
        'cashier' => ['pos.discount'],
    ];

    public static function default(string $role, string $permission): bool
    {
        return $role === 'owner' || in_array($permission, self::DEFAULTS[$role] ?? [], true);
    }
}
