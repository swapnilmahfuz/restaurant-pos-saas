<?php

namespace App\Domain\Kitchen;

use App\Domain\Delivery\Delivery;
use App\Domain\Inventory\Consumption;
use App\Domain\Pos\Counter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen tickets and item delivery. A ticket is an accepted order, so Pay First tickets exist only after payment and
 * Pay Later tickets from the moment staff accept the order. Kitchen views never read money columns.
 */
final class Tickets
{
    public const NEXT = ['queued' => 'preparing', 'preparing' => 'ready'];

    /** An accepted order that is not ready this many minutes after it was placed is flagged until the kitchen marks it ready. */
    public const OVERDUE_MINUTES = 30;

    /** How many orders are past the limit and still not ready. Ready clears the warning even while the food waits to be handed over. */
    public static function overdue(Counter $counter): int
    {
        return $counter->rows('pos_orders')->where('status', 'accepted')->whereIn('preparation_status', ['queued', 'preparing'])->whereNull('delivered_at')
            ->where('created_at', '<=', now()->subMinutes(self::OVERDUE_MINUTES))->count();
    }

    private const BOARD_COLUMNS = ['id', 'bill_id', 'day_number', 'order_ref', 'business_date', 'collection_token', 'note', 'table_id', 'preparation_status', 'created_at', 'preparing_at', 'ready_at', 'delivered_at', 'delivered_by', 'kitchen_version'];

    /** Tickets still to be made or collected, oldest first, without any financial data. The "delivered" view lists today's handed-over orders, newest first. */
    public static function board(Counter $counter, string $view = 'active'): Collection
    {
        $query = $counter->rows('pos_orders')->where('status', 'accepted')->select(self::BOARD_COLUMNS);
        if ($view !== 'delivered') {
            self::withoutReadyHome($query);
        }
        $orders = match ($view) {
            'delivered' => $query->whereNotNull('delivered_at')->where('business_date', $counter->businessDate())->orderByDesc('delivered_at')->limit(100)->get(),
            'preparing' => $query->whereIn('preparation_status', ['queued', 'preparing'])->whereNull('delivered_at')->orderBy('id')->limit(100)->get(),
            'overdue' => $query->whereIn('preparation_status', ['queued', 'preparing'])->whereNull('delivered_at')->where('created_at', '<=', now()->subMinutes(self::OVERDUE_MINUTES))->orderBy('id')->limit(100)->get(),
            'ready' => $query->where('preparation_status', 'ready')->whereNull('delivered_at')->orderBy('id')->limit(100)->get(),
            default => $query->whereIn('preparation_status', ['queued', 'preparing', 'ready'])->whereNull('delivered_at')->orderBy('id')->limit(100)->get(),
        };

        return self::withDetails($counter, $orders);
    }

    /** A home delivery order that is ready has left the kitchen: it waits on the Home delivery page for the rider. */
    private static function withoutReadyHome($query)
    {
        return $query->where(fn ($orders) => $orders->where('preparation_status', '!=', 'ready')
            ->orWhereNotIn('bill_id', DB::table('pos_bills')->where('delivery_channel', 'home')->select('id')));
    }

    /** How many orders each Active Orders tab holds. */
    public static function counts(Counter $counter): array
    {
        $open = self::withoutReadyHome($counter->rows('pos_orders')->where('status', 'accepted')->whereNull('delivered_at')->whereIn('preparation_status', ['queued', 'preparing', 'ready']))->selectRaw('preparation_status as s, COUNT(*) as n')->groupBy('preparation_status')->pluck('n', 's');
        $delivered = $counter->rows('pos_orders')->where('status', 'accepted')->whereNotNull('delivered_at')->where('business_date', $counter->businessDate())->count();
        $preparing = (int) ($open['queued'] ?? 0) + (int) ($open['preparing'] ?? 0);

        return ['active' => $preparing + (int) ($open['ready'] ?? 0), 'preparing' => $preparing, 'ready' => (int) ($open['ready'] ?? 0), 'delivered' => $delivered];
    }

    /** Paid or still owing, per order, for staff who may take payment. Kitchen-only roles never see money. */
    public static function payments(Counter $counter, Collection $orders): array
    {
        if (! $counter->can('pos.settle')) {
            return [];
        }
        $bills = $counter->rows('pos_bills')->whereIn('id', $orders->pluck('bill_id')->unique())->get(['id', 'status'])->keyBy('id');
        $owing = $counter->rows('pos_orders')->whereIn('bill_id', $orders->pluck('bill_id')->unique())->where('status', 'accepted')->groupBy('bill_id')->selectRaw('bill_id, SUM(total_minor) as due')->pluck('due', 'bill_id');
        $out = [];
        foreach ($orders as $order) {
            $paid = ($bills[$order->bill_id]->status ?? null) === 'settled';
            $out[$order->id] = ['paid' => $paid, 'due' => $paid ? 0 : (int) ($owing[$order->bill_id] ?? 0)];
        }

        return $out;
    }

    public static function ticket(Counter $counter, int|string $id): object
    {
        $order = $counter->rows('pos_orders')->where('id', $id)->where('status', 'accepted')
            ->select(self::BOARD_COLUMNS)->firstOrFail();

        $ticket = self::withDetails($counter, collect([$order]))->first();
        $ticket->order_type = $counter->rows('pos_bills')->where('id', $order->bill_id)->value('order_type');

        return $ticket;
    }

    private static function withDetails(Counter $counter, Collection $orders): Collection
    {
        $lines = $counter->rows('pos_order_lines')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')
            ->whereNotIn('product_id', Delivery::systemProducts($counter->staff->restaurant_id))
            ->get(['id', 'order_id', 'product_name', 'quantity', 'note', 'served_at', 'ready_at'])->groupBy('order_id');
        $tables = $counter->rows('dining_tables')->whereIn('id', $orders->pluck('table_id')->filter())->pluck('code', 'id');
        $bills = $orders->pluck('bill_id')->unique();
        $types = $counter->rows('pos_bills')->whereIn('id', $bills)->pluck('order_type', 'id');
        $homes = $counter->rows('pos_bills')->whereIn('id', $bills)->where('delivery_channel', Delivery::CHANNEL)->pluck('id')->flip();
        // earlier live orders of the same bill make a ticket an "additional order"
        $first = $counter->rows('pos_orders')->whereIn('bill_id', $bills)->where('status', '!=', 'cancelled')->groupBy('bill_id')->selectRaw('bill_id, MIN(id) as first_id')->pluck('first_id', 'bill_id');

        // one query for every held token, not one per ticket
        $held = $orders->whereNotNull('collection_token')->isEmpty() ? collect() : $counter->rows('pos_orders')->where('status', 'accepted')->whereNull('delivered_at')
            ->whereNotNull('collection_token')->get(['id', 'collection_token'])->map(fn ($row) => [(int) $row->id, mb_strtolower((string) $row->collection_token)]);

        return $orders->map(function ($order) use ($held, $lines, $tables, $first, $types, $homes) {
            $order->home = $homes->has($order->bill_id);
            $order->lines = $lines->get($order->id, collect());
            $order->order_type = $types[$order->bill_id] ?? null;
            $order->table = $order->table_id ? ($tables[$order->table_id] ?? null) : null;
            $order->additional = (int) ($first[$order->bill_id] ?? $order->id) < (int) $order->id
                || ($order->collection_token !== null && $held->contains(fn ($row) => $row[0] < (int) $order->id && $row[1] === mb_strtolower((string) $order->collection_token)));   // more food for a customer who still holds the token

            return $order;
        });
    }

    /**
     * Move a ticket forward. The kitchen has one button, "Food ready": a queued ticket goes straight to ready (the
     * preparing step is recorded at the same moment). Repeating a step that already happened is harmless; going back is refused.
     */
    public static function advance(Counter $counter, int $id, string $to): void
    {
        abort_unless(in_array($to, ['preparing', 'ready'], true), 422);
        $order = $counter->rows('pos_orders')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($order->status === 'accepted', 409, 'This order was cancelled or refunded.');
        if ($order->preparation_status === $to || ($to === 'preparing' && $order->preparation_status === 'ready')) {
            return;
        }
        abort_unless(in_array($order->preparation_status, ['queued', 'preparing'], true) && ($to === 'ready' || $order->preparation_status === 'queued'), 409, 'This ticket is not in the expected state. Reload the board.');
        if ($to === 'ready') {
            // an order needs at least one item; pressing Ready marks every item still unticked as ready in the same step
            $lines = $counter->rows('pos_order_lines')->where('order_id', $id);
            abort_unless((clone $lines)->exists(), 409, 'An order with no items cannot be Ready.');
            (clone $lines)->whereNull('ready_at')->update(['ready_at' => now(), 'ready_by' => $counter->staff->id]);
        }
        $changes = ['preparation_status' => $to, 'prepared_by' => $counter->staff->id, 'updated_at' => now(), 'kitchen_version' => DB::raw('kitchen_version + 1')];
        if ($to === 'ready') {
            $changes += ['ready_at' => now()] + ($order->preparing_at === null ? ['preparing_at' => now()] : []);
        } else {
            $changes['preparing_at'] = now();
        }
        $counter->rows('pos_orders')->where('id', $id)->update($changes);
        if ($to === 'ready' && $order->preparation_status === 'queued') {
            $counter->audit('kitchen.preparing', ['order_id' => $id]);
            Consumption::post($counter, $id, 'preparing');
        }
        $counter->audit('kitchen.'.$to, ['order_id' => $id]);
        Consumption::post($counter, $id, $to);
    }

    // ------------------------------------------------------------------ delivery

    /** Ready orders that still have items to serve, as the staff member may see them (waiters: their own tables only). */
    public static function toServe(Counter $counter): Collection
    {
        $orders = self::withoutReadyHome($counter->rows('pos_orders')->where('status', 'accepted')->where('preparation_status', 'ready')->whereNull('delivered_at'))
            ->select('id', 'bill_id', 'day_number', 'order_ref', 'business_date', 'collection_token', 'note', 'table_id', 'preparation_status', 'created_at', 'ready_at')->orderBy('id')->limit(100)->get();
        if ($counter->staff->role === 'waiter') {
            $mine = $counter->rows('table_visits')->where('status', 'open')->where('waiter_id', $counter->staff->id)->pluck('table_id');
            $orders = $orders->filter(fn ($order) => $mine->contains($order->table_id))->values();
        }

        return self::withDetails($counter, $orders);
    }

    /**
     * Tokens (physical pagers or tokens) that are with customers: orders not yet handed over. A token comes back to the
     * team when the food is handed over, or when the order is cancelled or refunded, and can then go to the next customer.
     *
     * @return array<int,string> in numeric order where they are numbers
     */
    public static function tokensInUse(Counter $counter): array
    {
        $tokens = $counter->rows('pos_orders')->where('status', 'accepted')->whereNull('delivered_at')->whereNotNull('collection_token')->pluck('collection_token')->map(fn ($token) => (string) $token)->unique()->all();
        usort($tokens, fn ($a, $b) => (ctype_digit($a) && ctype_digit($b)) ? (int) $a <=> (int) $b : strcmp($a, $b));

        return $tokens;
    }

    /** The lowest token number (1, 2, 3 ...) that is not in use. */
    public static function freeToken(array $inUse): int
    {
        $taken = array_flip(array_map('mb_strtolower', $inUse));
        $number = 1;
        while (isset($taken[(string) $number])) {
            $number++;
        }

        return $number;
    }

    /**
     * Today's orders with this token, in any state, so staff can tell a customer where their order is and hand it over.
     * Waiters only see their own tables' orders.
     */
    public static function byToken(Counter $counter, string $token): Collection
    {
        $orders = $counter->rows('pos_orders')->where('business_date', $counter->businessDate())->whereRaw('LOWER(collection_token) = ?', [mb_strtolower(trim($token))])
            ->select('id', 'bill_id', 'day_number', 'order_ref', 'business_date', 'collection_token', 'note', 'table_id', 'status', 'preparation_status', 'delivered_at', 'created_at', 'ready_at')->orderBy('id')->limit(20)->get();
        if ($counter->staff->role === 'waiter') {
            $mine = $counter->rows('table_visits')->where('status', 'open')->where('waiter_id', $counter->staff->id)->pluck('table_id');
            $orders = $orders->filter(fn ($order) => $mine->contains($order->table_id))->values();
        }

        return self::withDetails($counter, $orders);
    }

    /** Mark one item (line) or, without a line, every remaining item of the order as served. */
    public static function serve(Counter $counter, int $id, ?int $line): void
    {
        abort_unless($counter->can('orders.deliver'), 403);
        $order = $counter->rows('pos_orders')->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($counter->staff->role === 'waiter') {
            $owns = $order->table_id && $counter->rows('table_visits')->where('table_id', $order->table_id)->where('status', 'open')->where('waiter_id', $counter->staff->id)->exists();
            abort_unless($owns, 403, 'This table is not assigned to you.');
        }
        abort_unless($order->status === 'accepted', 409, 'This order was cancelled or refunded.');
        abort_unless($order->preparation_status === 'ready', 409, 'The kitchen has not marked this order ready.');
        $items = $counter->rows('pos_order_lines')->where('order_id', $id)->when($line, fn ($query) => $query->where('id', $line))->whereNull('served_at');
        abort_if($line && ! $counter->rows('pos_order_lines')->where('order_id', $id)->where('id', $line)->exists(), 404);
        $changed = (clone $items)->update(['served_at' => now(), 'served_by' => $counter->staff->id]);
        if ($changed === 0) {
            return;
        }
        if (! $counter->rows('pos_order_lines')->where('order_id', $id)->whereNull('served_at')->exists()) {
            $counter->rows('pos_orders')->where('id', $id)->update(['delivered_at' => now(), 'delivered_by' => $counter->staff->id, 'updated_at' => now()]);
        }
        $counter->audit('order.served', ['order_id' => $id, 'line_id' => $line, 'items' => $changed]);
    }
}
