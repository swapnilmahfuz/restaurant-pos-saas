<?php

namespace App\Domain\Kitchen;

use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\DB;

/**
 * The Active Orders sequence, enforced here and not on the screen:
 *   Ready (one press for the whole order, or the last item ticked) -> Delivered. Items may be ticked one by one first; undo works until the order is Ready.
 * Every action runs inside Counter::locked(), takes the order row lock, rejects a stale screen (order version) and a repeated
 * request (request id), and records who did it and when. Ready and Delivered never touch money.
 */
final class OrderFlow
{
    public const VIEWS = ['active' => 'Active', 'preparing' => 'Preparing', 'ready' => 'Ready', 'overdue' => 'Overdue', 'delivered' => 'Delivered'];

    /** Set one item ready or not ready. A click covers the whole quantity of the line. */
    public static function setLine(Counter $counter, int $id, int $line, bool $ready, int $version, string $op): void
    {
        $order = self::begin($counter, $id, $version, $op, 'line');
        if ($order === null) {
            return;
        }
        abort_unless(in_array($order->preparation_status, ['queued', 'preparing'], true), 409, 'This order is already Ready. Items are locked.');
        $row = $counter->rows('pos_order_lines')->where('order_id', $id)->where('id', $line)->lockForUpdate()->first();
        abort_if($row === null, 404);
        if (($row->ready_at !== null) !== $ready) {
            $counter->rows('pos_order_lines')->where('id', $line)->update($ready ? ['ready_at' => now(), 'ready_by' => $counter->staff->id] : ['ready_at' => null, 'ready_by' => null]);
            if ($ready && $order->preparation_status === 'queued') {
                Tickets::advance($counter, $id, 'preparing');
            }
            $counter->audit($ready ? 'kitchen.line_ready' : 'kitchen.line_undo', ['order_id' => $id, 'line_id' => $line]);
            // the last item ticked makes the whole order Ready (the Ready button does the same for every item at once)
            if ($ready && ! $counter->rows('pos_order_lines')->where('order_id', $id)->whereNull('ready_at')->exists()) {
                Tickets::advance($counter, $id, 'ready');
            }
        }
        self::finish($counter, $id, $op, 'line', $line);
    }

    /** The separate, manual order-level Ready. Refused unless there is at least one item and every item is ready. */
    public static function confirmReady(Counter $counter, int $id, int $version, string $op): void
    {
        $order = self::begin($counter, $id, $version, $op, 'ready');
        if ($order === null) {
            return;
        }
        Tickets::advance($counter, $id, 'ready');   // refuses an order with items still pending; bumps the version
        DB::table('kitchen_ops')->insert($counter->scope() + ['order_id' => $id, 'op' => $op, 'action' => 'ready', 'line_id' => null, 'staff_id' => $counter->staff->id, 'created_at' => now()]);
    }

    /** Hand the order over. Only after Ready. Marks the remaining items served; never marks anything paid. */
    public static function deliver(Counter $counter, int $id, int $version, string $op): void
    {
        $order = self::begin($counter, $id, $version, $op, 'deliver');
        if ($order === null) {
            return;
        }
        abort_unless($order->preparation_status === 'ready', 409, 'Confirm Ready before Delivered.');
        abort_if($order->delivered_at !== null, 409, 'This order is already Delivered.');
        Tickets::serve($counter, $id, null);
        self::finish($counter, $id, $op, 'deliver', null);
    }

    /** An audited way back from Ready to Preparing (owner or manager), for a mistake caught before hand-over. */
    public static function reopen(Counter $counter, int $id, string $reason, int $version, string $op): void
    {
        abort_unless(in_array($counter->staff->role, ['owner', 'manager'], true), 403, 'Only an owner or manager can reopen a Ready order.');
        $order = self::begin($counter, $id, $version, $op, 'reopen');
        if ($order === null) {
            return;
        }
        abort_unless($order->preparation_status === 'ready' && $order->delivered_at === null, 409, 'Only a Ready order that is not yet Delivered can be reopened.');
        $counter->rows('pos_orders')->where('id', $id)->update(['preparation_status' => 'preparing', 'ready_at' => null, 'updated_at' => now()]);
        $counter->audit('kitchen.reopened', ['order_id' => $id, 'reason' => $reason]);
        self::finish($counter, $id, $op, 'reopen', null);
    }

    /** Lock the order and run the shared checks. Returns null when this exact request was already done (a repeated tap or a retry). */
    private static function begin(Counter $counter, int $id, int $version, string $op, string $action): ?object
    {
        abort_if($counter->branch->kitchen_output === 'print', 403, 'This branch uses printed tickets only.');
        $order = $counter->rows('pos_orders')->where('id', $id)->lockForUpdate()->firstOrFail();
        $seen = DB::table('kitchen_ops')->where('restaurant_id', $counter->staff->restaurant_id)->where('op', $op)->first();
        if ($seen) {
            abort_unless((int) $seen->order_id === $id && $seen->action === $action, 409, 'This request id was already used.');

            return null;
        }
        abort_unless($order->status === 'accepted', 409, 'This order was cancelled or refunded.');
        abort_unless((int) $order->kitchen_version === $version, 409, 'This order changed on another device. The board was refreshed. Try again.');

        return $order;
    }

    private static function finish(Counter $counter, int $id, string $op, string $action, ?int $line): void
    {
        $counter->rows('pos_orders')->where('id', $id)->update(['kitchen_version' => DB::raw('kitchen_version + 1'), 'updated_at' => now()]);
        DB::table('kitchen_ops')->insert($counter->scope() + ['order_id' => $id, 'op' => $op, 'action' => $action, 'line_id' => $line, 'staff_id' => $counter->staff->id, 'created_at' => now()]);
    }
}
